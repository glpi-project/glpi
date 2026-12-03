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
use Glpi\Asset\Asset_PeripheralAsset;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryIdentifier;
use Glpi\DBAL\QueryParam;
use Glpi\Debug\Profiler;
use Glpi\Event;
use Glpi\Exception\Crud\AddException;
use Glpi\Exception\Crud\CloneException;
use Glpi\Exception\Crud\CrudException;
use Glpi\Exception\Crud\DeleteException;
use Glpi\Exception\Crud\PurgeException;
use Glpi\Exception\Crud\RestoreException;
use Glpi\Exception\Crud\UpdateException;
use Glpi\Exception\Crud\ValidationException;
use Glpi\Exception\Database\QueryException;
use Glpi\Exception\Database\StatementException;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Exception\TooManyResultsException;
use Glpi\Features\AssignableItem;
use Glpi\Features\CacheableListInterface;
use Glpi\Features\Clonable;
use Glpi\Features\DCBreadcrumbInterface;
use Glpi\Locale\LanguageRegistry;
use Glpi\Plugin\Hooks;
use Glpi\RichText\RichText;
use Glpi\RichText\UserMention;
use Glpi\Search\FilterableInterface;
use Glpi\Search\SearchOption;
use Glpi\Security\ShareTokenManager;
use Glpi\ShareableInterface;
use Glpi\Socket;
use Glpi\Toolbox\UuidStore;
use Glpi\UI\IllustrationManager;

use function Safe\getimagesize;
use function Safe\json_encode;
use function Safe\preg_grep;
use function Safe\preg_match;
use function Safe\preg_replace;
use function Safe\unlink;

/**
 * Common DataBase Table Manager Class - Persistent Object
 *
 * @phpstan-type ItemtypeRights array<int, string|array{short: string, long: string}>
 */
class CommonDBTM extends CommonGLPI
{
    /**
     * Data fields of the Item.
     *
     * @var array<string,mixed>
     */
    public array $fields = [];

    /**
     * Add/Update fields input. Filled during add/update process.
     *
     * @var false|array<string,mixed>
     */
    public false|array $input = [];

    /**
     * Updated fields keys. Filled during update process.
     *
     * @var list<string>
     */
    public array $updates = [];

    /**
     * Previous values of updated fields. Filled during update process.
     *
     * @var array<string,mixed>
     */
    public array $oldvalues = [];

    /**
     * Error messages indexed by field name, set when the last CRUD operation has been refused
     * for a business reason. Filled during add/update/delete/restore process.
     *
     * @var array<string,string>
     */
    protected array $validation_errors = [];

    /**
     * Error messages indexed by field name, set by `checkUnicity()` for the fields that broke a
     * unicity constraint.
     *
     * @var array<string,string>
     */
    private array $unicity_errors = [];

    /**
     * Whether the next CRUD operation must throw a `ValidationException` instead of returning
     * `false` when it is refused for a business reason. Set by the `*OrFail()` methods, and
     * consumed as soon as the operation starts, so nested operations are not affected.
     */
    private bool $throw_on_refusal = false;


    /**
     * Flag to determine whether changes must be logged into history.
     *
     */
    public bool $dohistory = false;

    /**
     * List of fields that must not be taken into account when logging history or computing last
     * modification date.
     *
     * @var string[]
     */
    public array $history_blacklist = [];

    /**
     * Flag to determine whether automatic messages must be generated on actions.
     *
     */
    public bool $auto_message_on_action = true;

    /**
     * Flag to determine whether a link to item form can be automatically generated via
     * self::getLink() method.
     *
     */
    public bool $no_form_page = false;

    /**
     * Flag to determine whether or not table name of item can be automatically generated via
     * self::getTable() method.
     *
     */
    protected static bool $notable = false;

    /**
     * List of fields that must not be taken into account for dictionary processing.
     *
     * @var string[]
     */
    public array $additional_fields_for_dictionnary = [];

    /**
     * List of linked item types on which entities information should be forwarded on update.
     *
     * An update is triggered on declared item types when the current item is updated.
     * It happens if the current item is linked to an entity using relation (foreign key or itemtype/items_id)
     * and other conditions (@see \CommonDBTM::forwardEntityInformations() and \CommonDBTM::forwardEntityInformations() call for more details).
     *
     * @var class-string<CommonDBTM>[]
     */
    protected static array $forward_entity_to = [];

    /**
     * Search option of item. Initialized on first call to self::getOptions() and used as cache.
     *
     *
     * @TODO Should be removed and replaced by real cache usage.
     */
    protected array|false $searchopt = false;

    public string $taborientation = self::TAB_VERTICAL;

    public bool $get_item_to_display_tab = true;

    /**
     * List of linked item types from plugins on which entities information should be forwarded on update.
     *
     */
    protected static array $plugins_forward_entity = [];

    /**
     * Flag to determine whether table name of item has a notepad.
     *
     */
    protected bool $usenotepad = false;

    /**
     * Computed/forced values of classes tables.
     * @var string[]
     */
    protected static array $tables_of = [];

    /**
     * Computed values of classes foreign keys.
     * @var string[]
     */
    protected static array $foreign_key_fields_of = [];


    /**
     * Fields to remove when querying data with api
     * @var string[]
     */
    public static array $undisclosedFields = [];

    /**
     * Current right that can be evaluated in "item_can" hook.
     * Variable is set prior to hook call then unset.
     */
    public ?int $right = null;

    /** @var array<class-string, array<string,mixed>> */
    private static array $search_options_cache = [];

    /**
     * If this method return true, a third 'Helpdesk view' display preference
     * will be configurable and used for the helpdesk interface.
     */
    public static function supportHelpdeskDisplayPreferences(): bool
    {
        return false;
    }

    /**
     * Return the table used to store this object
     *
     * @param string $classname Force class (to avoid late_binding on inheritance)
     *
     * @return string
     **/
    public static function getTable($classname = null)
    {
        if ($classname === null) {
            $classname = static::class;
        }

        if (!class_exists($classname) || $classname::$notable) {
            return '';
        }

        if (!isset(self::$tables_of[$classname]) || empty(self::$tables_of[$classname])) {
            self::$tables_of[$classname] = (new DbUtils())->getExpectedTableNameForClass($classname);
        }

        return self::$tables_of[$classname];
    }


    /**
     * force table value (used for config management for old versions)
     *
     * @param string $table name of the table to be forced
     *
     * @return void
     **/
    public static function forceTable($table)
    {
        self::$tables_of[static::class] = $table;
    }


    /**
     * @return string
     */
    public static function getForeignKeyField()
    {
        $classname = static::class;

        if (
            !isset(self::$foreign_key_fields_of[$classname])
            || empty(self::$foreign_key_fields_of[$classname])
        ) {
            self::$foreign_key_fields_of[$classname] = getForeignKeyFieldForTable(static::getTable());
        }

        return self::$foreign_key_fields_of[$classname];
    }

    /**
     * Return SQL path to access a field.
     *
     * @param string      $field     Name of the field (or SQL keyword like '*')
     * @param string|null $classname Forced classname (to avoid late_binding on inheritance)
     *
     * @return string
     *
     * @throws InvalidArgumentException
     * @throws LogicException
     **/
    public static function getTableField($field, $classname = null)
    {

        if (empty($field)) {
            throw new InvalidArgumentException('Argument $field cannot be empty.');
        }

        $tablename = static::getTable($classname);
        if (empty($tablename)) {
            throw new LogicException('Invalid table name.');
        }

        return sprintf('%s.%s', $tablename, $field);
    }

    /**
     * Returns the default service name to use when logging events.
     *
     * @return string
     */
    public static function getLogDefaultServiceName(): string
    {
        return '';
    }

    /**
     * Returns the default level to use when logging events.
     *
     * Cases:
     * 1: Critical (login error only)
     * 2: Severe (not used)
     * 3: Important (successful logins)
     * 4: Notices (add, delete, tracking)
     * 5: Complete (all)
     *
     * @return int
     */
    public static function getLogDefaultLevel(): int
    {
        return 4;
    }

    /**
     * Retrieve an item from the database and update $this->fields
     *
     * @param int|string $ID ID of the item to get (matched against the index field of the table, not necessarily the ID)
     *
     * @return bool true if succeed to find a single item matching $ID else false (no items or more than one item)
     * @see self::getIndexName()
     **/
    public function getFromDB($ID)
    {
        global $DB;
        // Make new database object and fill variables

        if ((string) $ID === '') {
            return false;
        }

        $iterator = $DB->request([
            'FROM'   => static::getTable(),
            'WHERE'  => [
                static::getTable() . '.' . static::getIndexName() => Toolbox::cleanInteger($ID),
            ],
            'LIMIT'  => 1,
        ]);

        if (count($iterator) === 1) {
            $this->fields = $iterator->current();
            $this->post_getFromDB();
            return true;
        } elseif (count($iterator) > 1) {
            throw new TooManyResultsException(
                sprintf(
                    '`%1$s::getFromDB()` expects to get one result, %2$s found in query "%3$s".',
                    static::class,
                    count($iterator),
                    $iterator->getSql()
                )
            );
        }

        return false;
    }

    /**
     * Hydrate an object from a resultset row
     *
     * @param array $rs The row
     *
     * @return void
     */
    public function getFromResultSet($rs)
    {
        // just set fields!
        $this->fields = $rs;
    }

    /**
     * Generator to browse object from an iterator
     * @see http://php.net/manual/en/language.generators.syntax.php
     *
     * @since 9.2
     *
     * @param DBmysqlIterator $iter Iterator instance
     *
     * @return iterable<CommonDBTM>
     */
    public static function getFromIter(DBmysqlIterator $iter)
    {
        $item = new static();

        foreach ($iter as $row) {
            if (!isset($row[static::getIndexName()])) {
                continue;
            }
            if ($item->getFromDB($row[static::getIndexName()])) {
                yield $item;
            }
        }
    }

    /**
     * Update the current object fields with data from database, only if there's single entry matching the criteria
     *
     * If there's more than one entry, an error is triggered
     *
     * return true if the matched object was found and updated, false otherwise (no match or multiple matches)
     * @param array $criteria search criteria
     *
     * @return bool
     * @since 9.2
     *
     * @phpstan-impure
     */
    public function getFromDBByCrit(array $criteria)
    {
        global $DB;

        $criteria = [
            'SELECT' => static::getIndexName(),
            'FROM'   => static::getTable(),
            'WHERE'  => $criteria,
        ];

        $iter = $DB->request($criteria);
        if (count($iter) === 1) {
            $row = $iter->current();
            return $this->getFromDB($row[static::getIndexName()]);
        } elseif (count($iter) > 1) {
            throw new TooManyResultsException(
                sprintf(
                    '`%1$s::getFromDBByCrit()` expects to get one result, %2$s found in query "%3$s" with values: %4$s.',
                    static::class,
                    count($iter),
                    $iter->getSql(),
                    json_encode($iter->getValues())
                )
            );
        }
        return false;
    }

    /**
     * Retrieve an item from the database by request. The request is an array
     * similar to the one expected in DB::request().
     *
     * @since 9.3
     *
     * @see DB::request()
     *
     * @param array $request expression
     *
     * @return bool true if succeed else false
     **/
    public function getFromDBByRequest(array $request)
    {
        global $DB;

        // Limit the request to the useful expressions
        $request = array_diff_key($request, [
            'FROM' => '',
            'SELECT' => '',
            'COUNT' => '',
            'GROUPBY' => '',
        ]);
        $request['FROM'] = static::getTable();
        $request['SELECT'] = static::getTable() . '.*';

        $iterator = $DB->request($request);
        if (count($iterator) === 1) {
            $this->fields = $iterator->current();
            $this->post_getFromDB();
            return true;
        } elseif (count($iterator) > 1) {
            throw new TooManyResultsException(
                sprintf(
                    '`%1$s::getFromDBByRequest()` expects to get one result, %2$s found in query "%3$s" with values "%4$s".',
                    static::class,
                    count($iterator),
                    $iterator->getSql(),
                    json_encode($iterator->getValues())
                )
            );
        }
        return false;
    }

    /**
     * Get the identifier of the current item
     *
     * @return int ID
     **/
    public function getID()
    {
        if (isset($this->fields[static::getIndexName()])) {
            return (int) $this->fields[static::getIndexName()];
        }
        return -1;
    }

    /**
     * Actions done at the end of the getFromDB function
     *
     * @return void
     **/
    public function post_getFromDB() {}

    public function getFormFields(): array
    {
        $fields = [
            'name', 'firstname', 'template_name', '_template_is_active', 'states_id', static::getForeignKeyField(), 'is_helpdesk_visible',
            '_dc_breadcrumbs', 'locations_id', 'item_type', 'itemtype', 'date_domaincreation', $this->getTypeForeignKeyField(),
            'usertitles_id', 'registration_number', 'phone', 'phone2', 'phonenumber', 'mobile', 'fax', 'website', 'email',
            'address', 'town', 'postcode', 'state', 'country', 'date_expiration', 'ref', 'users_id_tech',
            'manufacturers_id', 'groups_id_tech', $this->getModelForeignKeyField(), 'contact_num', 'serial', 'contact', 'otherserial',
            'sysdescr', 'snmpcredentials_id', 'users_id', 'is_global', 'size', 'networks_id', 'groups_id', 'uuid', 'version',
            'comment', 'ram', 'alarm_threshold', 'brand', 'begin_date', 'autoupdatesystems_id', 'pictures', 'is_active', 'last_boot',
        ];
        return array_filter($fields, function ($f) {
            $assignable_item = Toolbox::hasTrait(static::class, AssignableItem::class);
            if ($assignable_item && in_array($f, ['groups_id', 'groups_id_tech'], true)) {
                return true;
            }
            return $f !== null && (str_starts_with($f, '_') || $this->isField($f));
        });
    }

    /**
     * Print the item generic form
     * Use a twig template to detect automatically fields and display them in a two column layout
     *
     * @param int                 $ID        ID of the item
     * @param array<string,mixed> $options   possible optional options:
     *     - target for the Form
     *     - withtemplate : 1 for newtemplate, 2 for newobject from template
     *
     * @return bool true if displayed  false if item not found or not right to display
     */
    public function showForm($ID, array $options = [])
    {
        global $CFG_GLPI;

        $this->initForm($ID, $options);
        $new_item = static::isNewID($ID);
        $in_modal = (bool) ($_GET['_in_modal'] ?? false);
        $cluster = !$new_item && in_array(static::class, $CFG_GLPI['cluster_types'], true)
            ? Cluster::getClusterByItem($this)
            : null;
        TemplateRenderer::getInstance()->display('generic_show_form.html.twig', [
            'item'   => $this,
            'params' => $options,
            'no_header' => !$new_item && !$in_modal,
            'cluster' => $cluster,
            'field_order' => $this->getFormFields(),
        ]);
        return true;
    }

    /**
     * Retrieve locked field for the current item
     *
     * @return array
     * @used-by templates/components/form/itemvirtualmachine.html.twig
     * @used-by templates/components/form/networkname.html.twig
     * @used-by templates/components/form/item_device.html.twig
     * @used-by templates/generic_show_form.html.twig
     */
    public function getLockedFields()
    {
        $locks = [];
        $lockedfield = new Lockedfield();
        if (
            !$this instanceof Lockedfield
            && !$this->isNewItem()
            && $lockedfield->isHandled($this)
        ) {
            $locks = $lockedfield->getLockedValues(static::class, $this->fields['id']);
        }

        return $locks;
    }

    /**
     * Actions done to not show some fields when getting a single item from API calls
     *
     * @param array<string,mixed> $fields Fields to unset undisclosed
     *
     * @return void
     */
    public static function unsetUndisclosedFields(&$fields)
    {
        foreach (static::$undisclosedFields as $key) {
            unset($fields[$key]);
        }
    }

    /**
     * Retrieve all items from the database
     *
     * @param array        $condition WHERE condition used to filter (can be empty to get all)
     * @param array|string $order     ORDER field (can be empty)
     * @param int      $limit     LIMIT sql clause
     *
     * @return array all retrieved data in an associative array by id
     **/
    public function find($condition = [], $order = [], $limit = null)
    {
        global $DB;

        $criteria = [
            'FROM'   => static::getTable(),
        ];

        if (count($condition)) {
            $criteria['WHERE'] = $condition;
        }

        if (!is_array($order)) {
            $order = [$order];
        }
        if (count($order)) {
            $criteria['ORDERBY'] = $order;
        }

        if ((int) $limit > 0) {
            $criteria['LIMIT'] = (int) $limit;
        }

        $data = [];
        $iterator = $DB->request($criteria);
        foreach ($iterator as $line) {
            $data[$line['id']] = $line;
        }

        return $data;
    }

    /**
     * Get the name of the index field
     *
     * @return string name of the index field
     **/
    public static function getIndexName()
    {
        return "id";
    }

    /**
     * Get an empty item - defines item fields default values
     *
     * A fresh item (created with `new MyItem()`) has an empty fields property,
     * This method populate the fields with defaults values defined here.
     *
     * @return bool true if succeed else false
     **/
    public function getEmpty()
    {
        global $DB;

        // make an empty database object
        $table = static::getTable();

        if (
            !empty($table)
            && ($fields = $DB->listFields($table))
        ) {
            foreach (array_keys($fields) as $key) {
                $this->fields[$key] = "";
            }
        } else {
            return false;
        }

        if (
            array_key_exists('entities_id', $this->fields)
            && isset($_SESSION["glpiactive_entity"])
        ) {
            $this->fields['entities_id'] = Session::getActiveEntity();
        }

        $this->post_getEmpty();

        // Call the plugin hook - $this->fields can be altered
        Plugin::doHook(Hooks::ITEM_EMPTY, $this);
        return true;
    }

    /**
     * Actions done at the end of the getEmpty function
     *
     * @return void
     **/
    public function post_getEmpty() {}

    /**
     * Get type to register log on
     *
     * @since 0.83
     *
     * @return array array of type + ID
     **/
    public function getLogTypeID()
    {
        return [static::class, $this->fields['id']];
    }

    /**
     * Update the item in the database
     *
     * @param string[] $updates   fields to update
     * @param string[] $oldvalues array of old values of the updated fields
     *
     * @return bool
     **/
    public function updateInDB($updates, $oldvalues = [])
    {
        global $DB;

        $tobeupdated = [];
        foreach ($updates as $field) {
            if (array_key_exists($field, $this->fields)) {
                if (array_key_exists($field, $oldvalues) && $this->fields[$field] == $oldvalues[$field]) {
                    unset($oldvalues[$field]);
                }
                $tobeupdated[$field] = $this->fields[$field];
            } else {
                trigger_error(
                    sprintf('The `%s` field cannot be updated as its value is not defined.', $field),
                    E_USER_WARNING
                );
                // Clean oldvalues
                unset($oldvalues[$field]);
            }
        }
        if (count($tobeupdated) === 0) {
            return false;
        }
        $DB->update(
            static::getTable(),
            $tobeupdated,
            ['id' => $this->fields['id']]
        );
        $affected_rows = $DB->getAffectedRows();

        if (count($oldvalues) && $affected_rows > 0) {
            Log::constructHistory($this, $oldvalues, $this->fields);
            $this->getFromDB($this->fields[static::getIndexName()]);
        }

        return ($affected_rows >= 0);
    }

    /**
     * Add an item to the database
     *
     * @return int|false new ID of the item is insert successful else false
     **/
    public function addToDB()
    {
        global $DB;

        $nb_fields = count($this->fields);
        if ($nb_fields > 0) {
            $params = [];
            foreach ($this->fields as $key => $value) {
                //FIXME: why is that handled here?
                if ((static::class === ProfileRight::class) && ($value === '')) {
                    $value = 0;
                }
                if ($value === 'NULL' || $value === 'null') {
                    $value = null;
                }
                $params[$key] = $value;
            }

            $result = $DB->insert(static::getTable(), $params);
            if ($result) {
                if (
                    !isset($this->fields['id'])
                    || is_null($this->fields['id'])
                    || ((int) $this->fields['id'] === 0)
                ) {
                    $this->fields['id'] = $DB->insertId();
                }

                $this->getFromDB($this->fields[static::getIndexName()]);

                return $this->fields['id'];
            }
        }
        return false;
    }

    /**
     * Restore item = set deleted flag to 0
     *
     * @return bool true if succeed else false
     **/
    public function restoreInDB()
    {
        global $DB;

        if ($this->maybeDeleted()) {
            $params = ['is_deleted' => 0];
            // Auto set date_mod if exsist
            if (isset($this->fields['date_mod'])) {
                $params['date_mod'] = Session::getCurrentTime();
            }

            $DB->update(static::getTable(), $params, ['id' => $this->fields['id']]);
            return true;
        }
        return false;
    }

    /**
     * Mark deleted or purge an item in the database
     *
     * @param bool $force force the purge of the item (not used if the table do not have a deleted field)
     *               (default false)
     *
     * @return bool true if succeed else false
     **/
    public function deleteFromDB($force = false)
    {
        global $DB;

        if (
            $force
            || !$this->maybeDeleted()
            || ($this->useDeletedToLockIfDynamic()
              && !$this->isDynamic())
        ) {
            $this->cleanDBonPurge();
            if ($this instanceof CommonDropdown) {
                $this->cleanTranslations();
            }
            $this->cleanHistory();
            $this->cleanRelationData();
            $this->cleanRelationTable();

            $result = $DB->delete(
                static::getTable(),
                [
                    'id' => $this->fields['id'],
                ]
            );
            if ($result) {
                $this->post_deleteFromDB();
                if ($this instanceof CacheableListInterface) {
                    $this->invalidateListCache();
                }
                return true;
            }
        } else {
            // Auto set date_mod if exsist
            $toadd = [];
            if (isset($this->fields['date_mod'])) {
                $toadd['date_mod'] = Session::getCurrentTime();
            }

            $DB->update(
                static::getTable(),
                [
                    'is_deleted' => 1,
                ] + $toadd,
                [
                    'id' => $this->fields['id'],
                ]
            );
            $this->cleanDBonMarkDeleted();
            return true;
        }

        return false;
    }

    /**
     * Clean data in the tables which have linked the deleted item
     *
     * @return void
     **/
    public function cleanHistory()
    {
        global $DB;

        if ($this->dohistory) {
            $DB->delete(
                'glpi_logs',
                [
                    'itemtype'  => static::class,
                    'items_id'  => $this->fields['id'],
                ]
            );
        }
    }

    /**
     * Detach items related to current item.
     * Related items will be either:
     * - attached to replacement item having ID specified in `_replace_by` input;
     * - detached from the item (foreign key field will be set to empty).
     *
     * @FIXME Method should be renamed to reflect its precise role (e.g. `detachRelatedItems()`).
     *
     * @return void
     **/
    public function cleanRelationData()
    {
        global $DB;

        $RELATION = getDbRelations();
        if (isset($RELATION[static::getTable()])) {
            $newval = (isset($this->input['_replace_by']) ? (int) $this->input['_replace_by'] : 0);

            foreach ($RELATION[static::getTable()] as $tablename => $fields) {
                if ($tablename[0] == '_') {
                    // Relation in tables prefixed by `_` are manually handled.
                    continue;
                }

                $itemtype = getItemTypeForTable($tablename);
                $is_clonable = $itemtype !== null
                    && is_a($itemtype, self::class, true)
                    && (
                        !(new ReflectionClass($itemtype))->isAbstract()
                        || (new ReflectionMethod($itemtype, 'getById'))->class !== self::class
                    );

                if (!$is_clonable) {
                    trigger_error(
                        sprintf('Unable to update relations between %s and %s tables.', static::getTable(), $tablename),
                        E_USER_WARNING
                    );
                    continue;
                }

                $id_field = $itemtype::getIndexName();

                foreach ($fields as $field) {
                    if (is_array($field)) {
                        // Relation based on 'itemtype'/'items_id' (polymorphic relationship)
                        if (is_a($itemtype, IPAddress::class, true) && in_array('mainitemtype', $field) && in_array('mainitems_id', $field)) {
                            // glpi_ipaddresses relationship that does not respect naming conventions
                            $itemtype_field = 'mainitemtype';
                            $items_id_field = 'mainitems_id';
                        } else {
                            $itemtype_matches = preg_grep('/^itemtype/', $field);
                            $items_id_matches = preg_grep('/^items_id/', $field);
                            $itemtype_field = reset($itemtype_matches);
                            $items_id_field = reset($items_id_matches);
                        }
                        $criteria = [
                            $itemtype_field => static::class,
                            $items_id_field => $this->getID(),
                        ];
                        $update = [
                            $items_id_field => $newval,
                        ];
                        if ($newval === 0) {
                            $update[$itemtype_field] = 'NULL';
                        }
                    } else {
                        // Relation based on single foreign key
                        $criteria = [
                            $field => $this->getID(),
                        ];
                        $update = [
                            $field => $newval,
                        ];
                    }

                    $result = $DB->request(
                        [
                            'FROM'  => $tablename,
                            'WHERE' => $criteria,
                        ]
                    );
                    foreach ($result as $data) {
                        $item = $itemtype::getById($data[$id_field]);
                        $input =  [
                            $id_field       => $data[$id_field],
                            '_disablenotif' => true,
                            '_skip_locks'   => true,
                        ] + $update;

                        //prevent lock if item is dynamic
                        //as the dictionary rules are played out during the inventory anyway
                        if (isset($data['is_dynamic'])) {
                            $input['is_dynamic'] = $data['is_dynamic'];
                        }

                        $item->update($input);
                    }
                }
            }
        }
    }

    /**
     * Actions done after the DELETE of the item in the database
     *
     * @return void
     **/
    public function post_deleteFromDB() {}

    /**
     * Actions done when item is deleted from the database
     *
     * Method called before item is really deleted from database.
     * @see CommonDBTM::deleteFromDB()
     * @return void
     **/
    public function cleanDBonPurge() {}

    /**
     * Delete children items and relation with other items from database.
     *
     * @param array $relations_classes List of classname on which deletion will be done
     *                                 Classes needs to extends CommonDBConnexity.
     *
     * @return void
     **/
    protected function deleteChildrenAndRelationsFromDb(array $relations_classes)
    {
        foreach ($relations_classes as $classname) {
            if (!is_a($classname, CommonDBConnexity::class, true)) {
                trigger_error(
                    sprintf(
                        'Unable to clean elements of class %s as it does not extends "CommonDBConnexity"',
                        $classname
                    ),
                    E_USER_WARNING
                );
                continue;
            }

            /** @var CommonDBConnexity $relation_item */
            $relation_item = new $classname();
            $relation_item->cleanDBonItemDelete(static::class, $this->fields['id']);
        }
    }

    /**
     * Clean translations associated to a dropdown
     *
     * @since 0.85
     *
     * @return void
     **/
    public function cleanTranslations()
    {
        // Do not try to clean is dropdown translation is globally off
        if ($this instanceof CommonDropdown && $this->maybeTranslated()) {
            $translation = new DropdownTranslation();
            $translation->deleteByCriteria([
                'itemtype' => static::class,
                'items_id' => $this->getID(),
            ]);
        }
    }

    /**
     * Purge items related to current item.
     *
     * @FIXME Method should be renamed to reflect its precise role (e.g. `purgeRelatedItems()`).
     *
     * @return void
     */
    public function cleanRelationTable()
    {
        global $CFG_GLPI, $DB;

        if (in_array(static::class, $CFG_GLPI['assignable_types'], true)) {
            $group_item = new Group_Item();
            $group_item->deleteByCriteria(
                [
                    'itemtype' => static::class,
                    'items_id' => $this->getID(),
                ],
                true
            );
        }

        if (in_array(static::class, $CFG_GLPI['agent_types'], true)) {
            // Agent does not extend CommonDBConnexity
            $agent = new Agent();
            $agent->deleteByCriteria(['itemtype' => static::class, 'items_id' => $this->getID()]);
        }

        if (in_array(static::class, $CFG_GLPI['databaseinstance_types'], true)) {
            // DatabaseInstance does not extends CommonDBConnexity
            $dbinstance = new DatabaseInstance();
            $dbinstance->deleteByCriteria(['itemtype' => static::class, 'items_id' => $this->getID()], true);
        }

        if (in_array(static::class, $CFG_GLPI['plug_types'], true)) {
            $plug = new Plug();
            $plug->deleteByCriteria(['items_id_main' => $this->fields['id'], 'itemtype_main' => static::class], true);
        }

        if (in_array(static::class, $CFG_GLPI['itemdevices_types'], true)) {
            Item_Devices::cleanItemDeviceDBOnItemDelete(
                static::class,
                $this->getID(),
                !empty($this->input['keep_devices'])
            );
        }

        // If this type have NOTEPAD, clean one associated to purged item
        if ($this->usenotepad) {
            $note = new Notepad();
            $note->cleanDBonItemDelete(static::class, $this->fields['id']);
        }

        if (
            $this instanceof User
            || in_array(static::class, $CFG_GLPI['unread_types'], true)
            || in_array(static::class, $CFG_GLPI['unread_parent_types'], true)
        ) {
            UnreadItem::cleanForItem($this);
        }

        if (in_array(static::class, $CFG_GLPI['ticket_types'], true)) {
            // Clean ticket open against the item
            $job         = new Ticket();
            $itemsticket = new Item_Ticket();

            $iterator = $DB->request([
                'FROM'   => 'glpi_items_tickets',
                'WHERE'  => [
                    'items_id'  => $this->getID(),
                    'itemtype'  => static::class,
                ],
            ]);

            foreach ($iterator as $data) {
                $cnt = countElementsInTable('glpi_items_tickets', ['tickets_id' => $data['tickets_id']]);
                $itemsticket->delete(["id" => $data["id"]]);
                if ($cnt === 1 && !$CFG_GLPI["keep_tickets_on_delete"]) {
                    $job->delete(["id" => $data["tickets_id"]]);
                }
            }
        }

        if (in_array(static::class, $CFG_GLPI['line_types'], true)) {
            $this->deleteChildrenAndRelationsFromDb([
                Item_Line::class,
            ]);
        }

        $lockedfield = new Lockedfield();
        if ($lockedfield->isHandled($this)) {
            $lockedfield->itemDeleted();
        }

        // Delete relation items and child items from DB
        $polymorphic_types_mapping = [
            Appliance_Item::class          => $CFG_GLPI['appliance_types'],
            Appliance_Item_Relation::class => $CFG_GLPI['appliance_relation_types'],
            Certificate_Item::class        => $CFG_GLPI['certificate_types'],
            Change_Item::class             => $CFG_GLPI['ticket_types'],
            Asset_PeripheralAsset::class   => $CFG_GLPI['directconnect_types'],
            Consumable::class              => $CFG_GLPI['consumables_types'],
            Contract_Item::class           => $CFG_GLPI['contract_types'],
            Document_Item::class           => Document::getItemtypesThatCanHave(),
            Domain_Item::class             => $CFG_GLPI['domain_types'],
            Infocom::class                 => Infocom::getItemtypesThatCanHave(),
            Item_Cluster::class            => $CFG_GLPI['cluster_types'],
            Item_Disk::class               => $CFG_GLPI['disk_types'],
            Item_Enclosure::class          => $CFG_GLPI['rackable_types'],
            Item_Kanban::class             => $CFG_GLPI['kanban_types'],
            Item_OperatingSystem::class    => $CFG_GLPI['operatingsystem_types'],
            Item_Problem::class            => $CFG_GLPI['ticket_types'],
            Item_Project::class            => $CFG_GLPI['project_asset_types'],
            Item_Rack::class               => $CFG_GLPI['rackable_types'],
            Item_SoftwareLicense::class    => $CFG_GLPI['software_types'],
            Item_SoftwareVersion::class    => $CFG_GLPI['software_types'],
            // specific case, see above Item_Ticket::class             => $CFG_GLPI['ticket_types'],
            KnowbaseItem_Item::class       => $CFG_GLPI['kb_types'],
            NetworkPort::class             => $CFG_GLPI['networkport_types'],
            ReservationItem::class         => $CFG_GLPI['reservation_types'],
            Socket::class                   => $CFG_GLPI['socket_types'],
            VObject::class                 => $CFG_GLPI['planning_types'],
        ];

        $to_delete = [];
        foreach ($polymorphic_types_mapping as $target_itemtype => $source_itemtypes) {
            if (in_array(static::class, $source_itemtypes, true)) {
                $to_delete[] = $target_itemtype;
            }
        }
        $this->deleteChildrenAndRelationsFromDb($to_delete);
    }

    /**
     * Actions done when item flag deleted is set to an item
     *
     * @return void
     **/
    public function cleanDBonMarkDeleted() {}

    /**
     * Save the input data in the Session
     *
     * @since 0.84
     *
     * @return void
     **/
    protected function saveInput()
    {
        $_SESSION['saveInput'][static::class] = $this->input;
    }

    /**
     * Clear the saved data stored in the session
     *
     * @since 0.84
     *
     * @return void
     **/
    protected function clearSavedInput()
    {
        unset($_SESSION['saveInput'][static::class]);
    }

    /**
     * Get the data saved in the session
     *
     * @since 0.84
     *
     * @param array $default Array of value used if session is empty
     *
     * @return array Array of value
     **/
    protected function restoreInput(array $default = [])
    {
        if (isset($_SESSION['saveInput'][static::class])) {
            $saved = $_SESSION['saveInput'][static::class];

            // clear saved data when restored (only need once)
            $this->clearSavedInput();

            return $saved;
        }

        return $default;
    }

    /**
     * Extract the main item form options from the URL query parameters.
     *
     * @param array $query_params
     * @return array
     */
    public function getFormOptionsFromUrl(array $query_params): array
    {
        return [];
    }

    /**
     * Restore data saved in the session to $this->input
     *
     * @since 9.5.5
     *
     * @param array $saved Array of values saved in session
     *
     * @return void
     **/
    protected function restoreSavedValues(array $saved = [])
    {
        if (count($saved)) {
            // restore saved values as input (to manage uploaded img)
            $this->input = $saved;

            foreach ($saved as $name => $value) {
                if (
                    $this instanceof CommonITILObject
                    && $name === 'status'
                    && !CommonITILObject::isAllowedStatus($this->fields[$name], $value)
                ) {
                    continue;
                }
                if (isset($this->fields[$name])) {
                    $this->fields[$name] = $value;
                }
            }
        }
    }

    // Common functions

    /**
     * Get the error messages, indexed by field name, of the last CRUD operation that has been
     * refused for a business reason.
     *
     * Only populated when the refusal is able to tell which fields are at fault; a refusal
     * coming from `prepareInputForAdd()`, `prepareInputForUpdate()`, `pre_deleteItem()` or from
     * a plugin hook usually reports itself through `Session::addMessageAfterRedirect()` instead.
     *
     * @return array<string,string>
     */
    final public function getValidationErrors(): array
    {
        return $this->validation_errors;
    }

    /**
     * Refuse the ongoing CRUD operation if `$this->input` has been cleared.
     *
     * `prepareInputForAdd()`, `prepareInputForUpdate()` and the `pre_*` plugin hooks all cancel
     * the operation by setting `$this->input` to `false` or to an empty array.
     *
     * @phpstan-assert array<string,mixed> $this->input
     *
     * @throws ValidationException
     */
    private function refuseIfInputIsCleared(string $reason): void
    {
        if (!$this->input || !is_array($this->input)) {
            throw new ValidationException(
                \sprintf('Operation on %s cancelled by %s.', static::class, $reason)
            );
        }
    }

    /**
     * Record a business refusal of the ongoing CRUD operation.
     *
     * @throws ValidationException if the operation has been called through a `*OrFail()` method
     */
    private function refuse(ValidationException $refusal, bool $throw_on_refusal): false
    {
        $this->validation_errors = $refusal->getFieldErrors();

        if ($throw_on_refusal) {
            throw $refusal;
        }

        return false;
    }

    /**
     * Build the refusal of an operation on an item that cannot be found.
     *
     * @param array<string,mixed> $input
     */
    private function getNotFoundRefusal(array $input): ValidationException
    {
        return new ValidationException(
            \sprintf('The %s #%s cannot be found.', static::class, $input[static::getIndexName()] ?? ''),
            __('Item not found')
        );
    }

    /**
     * Get the value of the `throw_on_refusal` flag for the operation that starts, and reset it so
     * that the nested operations are not affected.
     */
    private function consumeThrowOnRefusal(): bool
    {
        $throw_on_refusal = $this->throw_on_refusal;
        $this->throw_on_refusal = false;

        return $throw_on_refusal;
    }

    /**
     * Same as `add()`, but a business refusal throws a `ValidationException` instead of
     * returning `false`.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $options
     *
     * @return int the new ID of the added item
     *
     * @throws ValidationException if the addition has been refused for a business reason
     * @throws AddException        if the item cannot be added for a technical reason
     * @throws CloneException      if the item is a clone that cannot be created
     */
    final public function addOrFail(array $input, array $options = [], bool $history = true): int
    {
        $this->throw_on_refusal = true;
        try {
            $id = $this->add($input, $options, $history);
        } finally {
            $this->throw_on_refusal = false;
        }

        if ($id === false) {
            // Refused by an override of `add()` that does not rely on the generic flow
            throw new ValidationException(\sprintf('The creation of a %s has been refused.', static::class));
        }

        return (int) $id;
    }

    /**
     * Same as `update()`, but a business refusal throws a `ValidationException` instead of
     * returning `false`.
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed> $options
     *
     * @throws ValidationException if the update has been refused for a business reason, or if the
     *                             item to update cannot be found
     * @throws UpdateException     if the item cannot be updated for a technical reason
     */
    final public function updateOrFail(array $input, bool $history = true, array $options = []): true
    {
        $this->throw_on_refusal = true;
        try {
            $updated = $this->update($input, $history, $options);
        } finally {
            $this->throw_on_refusal = false;
        }

        if (!$updated) {
            // Refused by an override of `update()` that does not rely on the generic flow
            throw new ValidationException(
                \sprintf('The update of the %s #%s has been refused.', static::class, $input[static::getIndexName()] ?? '')
            );
        }

        return true;
    }

    /**
     * Same as `delete()`, but a business refusal throws a `ValidationException` instead of
     * returning `false`.
     *
     * @param array<string,mixed> $input
     *
     * @throws ValidationException if the deletion has been refused for a business reason, or if
     *                             the item to delete cannot be found
     * @throws DeleteException     if the item cannot be deleted for a technical reason
     * @throws PurgeException      if the item cannot be purged for a technical reason
     */
    final public function deleteOrFail(array $input, bool $force = false, bool $history = true): true
    {
        $this->throw_on_refusal = true;
        try {
            $deleted = $this->delete($input, $force, $history);
        } finally {
            $this->throw_on_refusal = false;
        }

        if (!$deleted) {
            // Refused by an override of `delete()` that does not rely on the generic flow
            throw new ValidationException(
                \sprintf('The deletion of the %s #%s has been refused.', static::class, $input[static::getIndexName()] ?? '')
            );
        }

        return true;
    }

    /**
     * Same as `restore()`, but a business refusal throws a `ValidationException` instead of
     * returning `false`.
     *
     * @param array<string,mixed> $input
     *
     * @throws ValidationException if the restoration has been refused for a business reason, or
     *                             if the item to restore cannot be found
     * @throws RestoreException    if the item cannot be restored for a technical reason
     */
    final public function restoreOrFail(array $input, bool $history = true): true
    {
        $this->throw_on_refusal = true;
        try {
            $restored = $this->restore($input, $history);
        } finally {
            $this->throw_on_refusal = false;
        }

        if (!$restored) {
            // Refused by an override of `restore()` that does not rely on the generic flow
            throw new ValidationException(
                \sprintf('The restoration of the %s #%s has been refused.', static::class, $input[static::getIndexName()] ?? '')
            );
        }

        return true;
    }

    /**
     * Add an item in the database with all it's items.
     *
     * @param array<string,mixed> $input   the _POST vars returned by the item form when press add
     * @param array<string,mixed> $options with the insert options
     *   - unicity_message : do not display message if item it a duplicate (default is yes)
     *   - disable_infocom_creation: do not automatically create infocom (default is false)
     * @param bool $history do history log ? (true by default)
     *
     * @return false|int the new ID of the added item, or false if the addition has been refused
     *                   for a business reason (invalid input, unicity constraint, cancellation
     *                   by a plugin hook). See `getValidationErrors()`.
     *
     * @throws AddException   if the item cannot be added for a technical reason (read-only
     *                        replica, failed database query)
     * @throws CloneException if the item is a clone that cannot be created
     **/
    public function add(array $input, $options = [], $history = true)
    {
        global $CFG_GLPI, $DB;

        $throw_on_refusal = $this->consumeThrowOnRefusal();

        if ($DB->isReplica()) {
            throw new AddException(
                \sprintf('Cannot add a %s: the database is a read-only replica.', static::class),
                CrudException::getReadOnlyDatabaseUserMessage()
            );
        }

        $this->validation_errors = [];

        // This means we are not adding a cloned object
        if (
            (!Toolbox::hasTrait($this, Clonable::class) || !isset($input['clone']))
            && method_exists($this, 'clone')
        ) {
            // This means we are asked to clone the object (old way). This will clone the clone method
            // that will set the clone parameter to true
            if (isset($input['_oldID'])) {
                $id_to_clone = $input['_oldID'];
            }
            if (isset($input['id'])) {
                $id_to_clone = $input['id'];
            }
            if (isset($id_to_clone) && $this->getFromDB($id_to_clone)) {
                $clone_id = $this->clone($input, $history);
                if ($clone_id === false) {
                    return $this->refuse(
                        new ValidationException(
                            \sprintf('The creation of the clone of the %s #%s has been refused.', static::class, $id_to_clone)
                        ),
                        $throw_on_refusal
                    );
                }
                $this->getFromDB($clone_id); // Load created items fields
                return $clone_id;
            }
        }

        // Store input in the object to be available in all sub-method / hook
        $this->input = $input;

        // Manage the _no_history
        if (!isset($this->input['_no_history'])) {
            $this->input['_no_history'] = !$history;
        }

        if (isset($this->input['add'])) {
            // Input from the interface
            // Save this data to be available if add fail
            $this->saveInput();
        }

        if (isset($this->input['add'])) {
            $this->input['_add'] = $this->input['add'];
            unset($this->input['add']);
        }

        try {
            // Call the plugin hook - $this->input can be altered
            // This hook get the data from the form, not yet altered
            Plugin::doHook(Hooks::PRE_ITEM_ADD, $this);
            $this->refuseIfInputIsCleared(Hooks::PRE_ITEM_ADD . ' hook');

            $this->input = $this->prepareInputForAdd($this->input);
            $this->refuseIfInputIsCleared('prepareInputForAdd()');

            // Call the plugin hook - $this->input can be altered
            // This hook get the data altered by the object method
            Plugin::doHook(Hooks::POST_PREPAREADD, $this);
            $this->refuseIfInputIsCleared(Hooks::POST_PREPAREADD . ' hook');

            // Check values to inject
            $this->filterValues(!isCommandLine());

            // Process business rules for assets
            $this->assetBusinessRules(RuleAsset::ONADD);
            $this->refuseIfInputIsCleared('the asset business rules');

            $this->fields = [];
            $table_fields = $DB->listFields(static::getTable());

            $this->pre_addInDB();

            foreach (array_keys($this->input) as $key) {
                if (
                    ($key[0] !== '_')
                    && isset($table_fields[$key])
                ) {
                    $this->fields[$key] = $this->input[$key];
                }
            }

            // Auto set date_creation if exist
            if (isset($table_fields['date_creation']) && !isset($this->input['date_creation'])) {
                $this->fields['date_creation'] = Session::getCurrentTime();
            }

            // Auto set date_mod if exist
            if (isset($table_fields['date_mod']) && !isset($this->input['date_mod'])) {
                $this->fields['date_mod'] = Session::getCurrentTime();
            }

            if (!$this->checkUnicity(true, $options)) {
                throw new ValidationException(
                    \sprintf('A unicity constraint refused the creation of a %s.', static::class),
                    '',
                    $this->unicity_errors
                );
            }

            $db_error = null;
            try {
                $added = $this->addToDB() !== false;
            } catch (QueryException|StatementException $e) {
                $added = false;
                $db_error = $e;
            }
            if (!$added) {
                throw new AddException(
                    \sprintf('Cannot write the new %s into the database.', static::class),
                    previous: $db_error
                );
            }

            if ($this->dohistory && $history) {
                $changes = [
                    0,
                    '',
                    '',
                ];
                Log::history(
                    $this->fields["id"],
                    static::class,
                    $changes,
                    0,
                    Log::HISTORY_CREATE_ITEM
                );
            }

            $this->post_addItem();
            if ($this instanceof CacheableListInterface) {
                $this->invalidateListCache();
            }
            $this->addMessageOnAddAction();

            // Auto create infocoms
            if (
                ($options['disable_infocom_creation'] ?? false) !== true
                && isset($CFG_GLPI["auto_create_infocoms"]) && $CFG_GLPI["auto_create_infocoms"]
                && (!isset($input['clone']) || !$input['clone'])
                && Infocom::canApplyOn($this)
            ) {
                $ic = new Infocom();
                if (!$ic->getFromDBforDevice(static::class, $this->fields['id'])) {
                    $ic->add([
                        'itemtype' => static::class,
                        'items_id' => $this->fields['id'],
                    ]);
                }
            }

            // If itemtype is in infocomtype and if states_id field is filled
            // and item is not a template
            if (
                Infocom::canApplyOn($this)
                && isset($this->input['states_id'])
                && (!isset($this->input['is_template'])
                    || !$this->input['is_template'])
                && !($this->input['clone'] ?? false)
            ) {
                //Check if we have to automatically fill dates
                Infocom::manageDateOnStatusChange($this);
            }
            Plugin::doHook(Hooks::ITEM_ADD, $this);
            Webhook::raise('new', $this);

            // As add have succeeded, clean the old input value
            if (isset($this->input['_add'])) {
                $this->clearSavedInput();
            }

            return $this->getID();
        } catch (ValidationException $e) {
            return $this->refuse($e, $throw_on_refusal);
        }
    }

    /**
     * Get the link to an item
     *
     * @param array<string,mixed> $options array of options
     *    - comments    : boolean / display comments
     *    - complete    : boolean / display completename instead of name
     *    - additional  : boolean / display additionals information
     *    - class       : string  / CSS class to add to the link
     *    - icon        : boolean / display item icon next to label
     *    - forceid     : boolean  override config and display item's ID (false by default)
     *    - tooltip     : boolean / display item tooltip (true by default)
     *
     * @return string HTML link
     **/
    public function getLink($options = [])
    {
        $p = [
            'class'      => '',
            'comments'   => false,
            'complete'   => false,
            'additional' => false,
            'icon'       => false,
            'forceid'    => false,
            'tooltip'    => true,
        ];
        if (array_key_exists('linkoption', $options)) {
            trigger_error('`linkoption` option is now ignored in `CommonDBTM::getLink()`.', E_USER_WARNING);
        }
        foreach ($options as $key => $val) {
            $p[$key] = $val;
        }

        if (!isset($this->fields['id'])) {
            return '';
        }

        $label = $this->getNameID(['complete' => $p['complete'], 'additional' => $p['additional']]);

        $comment = $p['comments'] && $this->can($this->fields['id'], READ)
            ? $this->getComments()
            : '';

        $link_url = !$this->no_form_page && $this->can($this->fields['id'], READ)
            ? $this->getLinkURL()
            : '';

        $link_title = $link_url !== ''
            ? $this->getName(['complete' => true])
            : '';

        $icon = $p['icon']
            ? static::getIcon()
            : '';

        $html = '';
        if ($link_url !== '') {
            $html .= sprintf(
                '<a href="%s"%s%s>',
                htmlescape($link_url),
                $p['tooltip'] ? sprintf(' data-bs-toggle="tooltip" data-bs-placement="bottom" title="%s"', htmlescape($link_title)) : '',
                $p['class'] !== '' ? sprintf(' class="%s"', htmlescape($p['class'])) : '',
            );
        }
        if ($icon !== '') {
            $html .= sprintf(
                '<i class="%s" aria-hidden="true"></i> ',
                htmlescape($icon)
            );
        }
        $html .= htmlescape($label);
        if ($comment !== '') {
            $html .= ' - ' . $comment; // Comment tooltip is already HTML encoded.
        }
        if ($link_url !== '') {
            $html .= '</a>';
        }

        return $html;
    }


    /**
     * Get the link url to an item
     *
     * @return string HTML link
     **/
    public function getLinkURL()
    {

        if (!isset($this->fields['id'])) {
            return '';
        }

        $link  = $this->getFormURLWithID($this->getID());
        $link .= ($this->isTemplate() ? "&withtemplate=1" : "");

        return $link;
    }


    /**
     * Add a message on add action
     *
     * @return void
     **/
    public function addMessageOnAddAction()
    {

        $addMessAfterRedirect = false;
        if (isset($this->input['_add'])) {
            $addMessAfterRedirect = true;
        }

        if (
            isset($this->input['_no_message'])
            || !$this->auto_message_on_action
        ) {
            $addMessAfterRedirect = false;
        }

        if ($addMessAfterRedirect) {
            $link = $this->getFormURL();
            if ($this->getName() == NOT_AVAILABLE) {
                //TRANS: %1$s is the itemtype, %2$d is the id of the item
                $this->fields['name'] = sprintf(
                    __('%1$s - ID %2$d'),
                    $this->getTypeName(1),
                    $this->fields['id']
                );
            }
            $opt = [ 'forceid' => $this instanceof CommonITILObject ];
            $display = (isset($this->input['_no_message_link']) ? htmlescape($this->getNameID($opt))
                                                            : $this->getLink($opt));

            // Do not display quotes
            //TRANS : %s is the description of the added item
            Session::addMessageAfterRedirect(sprintf(
                __s('%1$s: %2$s'),
                __s('Item successfully added'),
                $display
            ));
        }
    }


    /**
     * Add needed information to $input (example entities_id)
     *
     * @param array<string,mixed> $input data used to add the item
     *
     * @return array<string,mixed> the modified $input array
     **/
    public function addNeededInfoToInput($input)
    {
        return $input;
    }


    /**
     * Prepare input data for adding the item. If false, add is canceled.
     *
     * @param array<string, mixed> $input datas used to add the item
     *
     * @return false|array<string, mixed> the modified $input array
     **/
    public function prepareInputForAdd($input)
    {
        return $input;
    }


    /**
     * Actions done after the ADD of the item in the database
     *
     * @return void
     **/
    public function post_addItem()
    {

        UserMention::handleUserMentions($this);
    }


    /**
     * Update some elements of an item in the database.
     *
     * @param array<string,mixed> $input   the _POST vars returned by the item form when press update
     * @param bool                $history do history log ? (default true)
     * @param array<string,mixed> $options with the insert options
     *
     * @return bool true on success, false if the update has been refused for a business reason
     *              (invalid input, unicity constraint, cancellation by a plugin hook), or if the
     *              item to update cannot be found. See `getValidationErrors()`.
     *
     * @throws UpdateException if the item cannot be updated for a technical reason (read-only
     *                         replica, failed database query)
     **/
    public function update(array $input, $history = true, $options = [])
    {
        global $DB;

        $throw_on_refusal = $this->consumeThrowOnRefusal();

        if ($DB->isReplica()) {
            throw new UpdateException(
                \sprintf(
                    'Cannot update the %s #%s: the database is a read-only replica.',
                    static::class,
                    $input[static::getIndexName()] ?? ''
                ),
                CrudException::getReadOnlyDatabaseUserMessage()
            );
        }

        $this->validation_errors = [];

        if (!array_key_exists(static::getIndexName(), $input)) {
            return $this->refuse(
                new ValidationException(
                    \sprintf('Cannot update a %s without its `%s` field.', static::class, static::getIndexName())
                ),
                $throw_on_refusal
            );
        }

        if (!$this->getFromDB($input[static::getIndexName()])) {
            return $this->refuse($this->getNotFoundRefusal($input), $throw_on_refusal);
        }

        // Store input in the object to be available in all sub-method / hook
        $this->input = $input;

        // Manage the _no_history
        if (!isset($this->input['_no_history'])) {
            $this->input['_no_history'] = !$history;
        }

        if (isset($this->input['update'])) {
            // Input from the interface
            // Save this data to be available if add fail
            $this->saveInput();
        }

        if (isset($this->input['update'])) {
            $this->input['_update'] = $this->input['update'];
            unset($this->input['update']);
        }

        try {
            // Plugin hook - $this->input can be altered
            Plugin::doHook(Hooks::PRE_ITEM_UPDATE, $this);
            $this->refuseIfInputIsCleared(Hooks::PRE_ITEM_UPDATE . ' hook');

            $this->input = $this->prepareInputForUpdate($this->input);
            $this->refuseIfInputIsCleared('prepareInputForUpdate()');

            // Call the plugin hook - $this->input can be altered
            // This hook get the data altered by the object method
            Plugin::doHook(Hooks::POST_PREPAREUPDATE, $this);
            $this->refuseIfInputIsCleared(Hooks::POST_PREPAREUPDATE . ' hook');

            $this->filterValues(!isCommandLine());

            //Process business rules for assets
            $this->assetBusinessRules(RuleAsset::ONUPDATE);
            $this->refuseIfInputIsCleared('the asset business rules');

            // Valid input for update
            if (!$this->checkUnicity(false, $options)) {
                throw new ValidationException(
                    \sprintf('A unicity constraint refused the update of the %s #%s.', static::class, $this->getID()),
                    '',
                    $this->unicity_errors
                );
            }

            // Fill the update-array with changes
            $x               = 0;
            $this->updates   = [];
            $this->oldvalues = [];

            foreach (array_keys($this->input) as $key) {
                if ($DB->fieldExists(static::getTable(), $key)) {
                    // Prevent history for date statement (for date for example)
                    if (
                        is_null($this->fields[$key])
                        && ($this->input[$key] == 'NULL')
                    ) {
                        $this->fields[$key] = 'NULL';
                    }
                    // Compare item
                    $ischanged = true;
                    $searchopt = $this->getSearchOptionByField('field', $key, static::getTable());

                    if (isset($searchopt['datatype'])) {
                        switch ($searchopt['datatype']) {
                            case 'string':
                            case 'text':
                                $ischanged = (strcmp(
                                    (string) $this->fields[$key],
                                    (string) $this->input[$key]
                                ) != 0);
                                break;

                            case 'itemlink':
                                if ($key == 'name') {
                                    $ischanged = (strcmp(
                                        (string) $this->fields[$key],
                                        (string) $this->input[$key]
                                    ) != 0);
                                    break;
                                }
                                // else default

                                // no break
                            default:
                                $ischanged = ($this->fields[$key] != $this->input[$key]);
                                break;
                        }
                    } else {
                        // No searchoption case
                        $ischanged = ($this->fields[$key] != $this->input[$key]);
                    }
                    if ($ischanged) {
                        if ($key != "id") {
                            // Store old values
                            if (!in_array($key, $this->history_blacklist)) {
                                $this->oldvalues[$key] = $this->fields[$key];
                            }

                            $this->fields[$key] = $this->input[$key];
                            $this->updates[$x]  = $key;
                            $x++;
                        }
                    }
                }
            }
            if (count($this->updates)) {
                if (array_key_exists('date_mod', $this->fields)) {
                    // is a non blacklist field exists
                    if (count(array_diff($this->updates, $this->history_blacklist)) > 0) {
                        $this->fields['date_mod'] = Session::getCurrentTime();
                        $this->updates[$x++]      = 'date_mod';
                    }
                }
                $this->pre_updateInDB();

                $this->cleanLockeds();
                if (count($this->updates)) {
                    $db_error = null;
                    try {
                        $updated = $this->updateInDB(
                            $this->updates,
                            ($this->dohistory && $history ? $this->oldvalues : [])
                        );
                    } catch (QueryException|StatementException $e) {
                        $updated = false;
                        $db_error = $e;
                    }
                    if (!$updated) {
                        $this->restoreInput();
                        throw new UpdateException(
                            \sprintf('Cannot write the changes of the %s #%s into the database.', static::class, $this->getID()),
                            previous: $db_error
                        );
                    }

                    $this->manageLocks();
                    $this->addMessageOnUpdateAction();
                    Plugin::doHook(Hooks::ITEM_UPDATE, $this);

                    //Fill forward_entity_to array with itemtypes coming from plugins
                    if (isset(self::$plugins_forward_entity[static::class])) {
                        foreach (self::$plugins_forward_entity[static::class] as $itemtype) {
                            static::$forward_entity_to[] = $itemtype;
                        }
                    }
                    // forward entity information if needed
                    if (
                        count(static::$forward_entity_to)
                        && (in_array("entities_id", $this->updates)
                        || in_array("is_recursive", $this->updates))
                    ) {
                        $this->forwardEntityInformations();
                    }

                    // If itemtype is in infocomtype and if states_id field is filled
                    // and item not a template
                    if (
                        Infocom::canApplyOn($this)
                        && in_array('states_id', $this->updates)
                        && !$this->isTemplate()
                    ) {
                        //Check if we have to automatically fill dates
                        Infocom::manageDateOnStatusChange($this, false);
                    }
                }
            }

            // As update have succeed, clean the old input value
            if (isset($this->input['_update'])) {
                $this->clearSavedInput();
            }

            $this->post_updateItem($history);
            if ($this instanceof CacheableListInterface) {
                $this->invalidateListCache();
            }
            Webhook::raise('update', $this);

            return true;
        } catch (ValidationException $e) {
            return $this->refuse($e, $throw_on_refusal);
        }
    }


    /**
     * Clean locked fields from update, if needed
     *
     * @return void
     */
    protected function cleanLockeds()
    {
        if (
            ($this->input['_skip_locks'] ?? false) !== true
            && (
                (
                    isset($this->input['_transfer'])
                    // lock updated fields in transfer only if requested
                    && (isset($this->input['_lock_updated_fields']) && $this->input['_lock_updated_fields'])
                )
                || !isset($this->input['_transfer'])
            )
            && $this->isDynamic()
            && (in_array('is_dynamic', $this->updates) || isset($this->input['is_dynamic'])
            && $this->input['is_dynamic'] == true)
        ) {
            $lockedfield = new Lockedfield();
            $locks = $lockedfield->getFullLockedFields(static::class, $this->fields['id']);
            foreach ($locks as $lock) {
                $lock_field = $lock['field'];
                $idx = array_search($lock_field, $this->updates);
                if ($idx !== false) {
                    //do not update global lock value
                    if (!$lock['is_global']) {
                        $lockedfield->setLastValue(
                            static::class,
                            $this->fields['id'],
                            $lock_field,
                            $this->input['_raw' . $lock_field] ?? $this->input[$lock_field]
                        );
                    }
                    unset($this->updates[$idx]);
                    unset($this->input[$lock_field]);
                    $this->fields[$lock_field] = $this->oldvalues[$lock_field];
                    unset($this->oldvalues[$lock_field]);
                }
            }
            $this->updates = array_values($this->updates);
        }
    }

    /**
     * Manage fields that should be marked as locked
     *
     * @return void
     */
    protected function manageLocks()
    {
        global $DB;

        $lockedfield = new Lockedfield();
        if (
            (
                (
                    isset($this->input['_transfer'])
                    // lock updated fields in transfer only if requested
                    && (isset($this->input['_lock_updated_fields']) && $this->input['_lock_updated_fields'])
                )
                || !isset($this->input['_transfer'])
            )
            && $lockedfield->isHandled($this)
            && (!isset($this->input['is_dynamic']) || $this->input['is_dynamic'] == false)
        ) {
            $fields = array_values($this->updates);
            $fields = array_filter($fields, fn($f) => $f !== 'date_mod');
            $insert_stmt = $DB->buildInsert(
                $lockedfield->getTable(),
                [
                    'itemtype'        => static::class,
                    'items_id'        => $this->fields['id'],
                    'date_creation'   => Session::getCurrentTime(),
                    'field'           => new QueryParam(),
                ]
            );
            $stmt = $DB->prepare($insert_stmt);
            foreach ($fields as $field) {
                try {
                    $DB->executeStatement(
                        $stmt,
                        [...$insert_stmt->getParams(), $field]
                    );
                } catch (StatementException $e) {
                    if ($e->getCode() != 1062) {
                        throw new RuntimeException('Unable to add locked field!', code: $e->getCode(), previous: $e);
                    }
                }
            }
        }
    }

    /**
     * Forward entity information to linked items
     *
     * @return void
     **/
    protected function forwardEntityInformations()
    {
        global $DB;

        if (!isset($this->fields['id']) || $this->fields['id'] < 0) {
            return;
        }

        if (count(static::$forward_entity_to)) {
            foreach (static::$forward_entity_to as $type) {
                $item  = getItemForItemtype($type);
                $query = [
                    'SELECT' => ['id'],
                    'FROM'   => $item->getTable(),
                ];

                $OR = [];
                if ($item->isField('itemtype')) {
                    $OR[] = [
                        'itemtype'  => static::class,
                        'items_id'  => $this->getID(),
                    ];
                }
                if ($item->isField(static::getForeignKeyField())) {
                    $OR[] = [static::getForeignKeyField() => $this->getID()];
                }
                $query['WHERE'][] = ['OR' => $OR];

                $input = [
                    'entities_id'  => $this->getEntityID(),
                    '_transfer'    => 1,
                ];
                if ($this->maybeRecursive()) {
                    $input['is_recursive'] = $this->isRecursive();
                }

                $iterator = $DB->request($query);
                foreach ($iterator as $data) {
                    $input['id'] = $data['id'];
                    // No history for such update
                    $item->update($input, false);
                }
            }
        }
    }

    /**
     * Standard formatting for session message relative to an item update
     *
     * @param string $message Feedback message
     *
     * @return string Formatted message
     */
    final public function formatSessionMessageAfterAction(string $message): string
    {
        if (isset($this->input['_no_message_link'])) {
            $display = htmlescape($this->getNameID());
        } else {
            $display = $this->getLink();
        }

        return sprintf(__s('%1$s: %2$s'), htmlescape($message), $display);
    }

    /**
     * Add a message on update action
     *
     * @return void
     **/
    public function addMessageOnUpdateAction()
    {

        $addMessAfterRedirect = false;

        if (isset($this->input['_update'])) {
            $addMessAfterRedirect = true;
        }

        if (
            isset($this->input['_no_message'])
            || !$this->auto_message_on_action
        ) {
            $addMessAfterRedirect = false;
        }

        if ($addMessAfterRedirect) {
            if (!isset($this->fields['name'])) {
                //TRANS: %1$s is the itemtype, %2$d is the id of the item
                $this->fields['name'] = sprintf(
                    __('%1$s - ID %2$d'),
                    $this->getTypeName(1),
                    $this->fields['id']
                );
            }

            $message = $this->formatSessionMessageAfterAction(__('Item successfully updated'));
            Session::addMessageAfterRedirect($message);
        }
    }


    /**
     * Prepare input data for updating the item. If false, update is cancelled.
     *
     * @param array<string, mixed> $input data used to update the item
     *
     * @return false|array<string, mixed> the modified $input array
     **/
    public function prepareInputForUpdate($input)
    {
        $this->deleteUnusedCustomIllustrationFile($input);

        return $input;
    }

    private function deleteUnusedCustomIllustrationFile(array $input): void
    {
        if (
            // This item support illustrations?
            isset($this->fields['illustration'])
            // An illustration was set before these changes?
            && str_starts_with(
                $this->fields['illustration'],
                IllustrationManager::CUSTOM_ILLUSTRATION_PREFIX,
            )
            // A new illustration value exist in the input?
            && isset($input['illustration'])
            // The new illustration value is different?
            && $input['illustration'] !== $this->fields['illustration']
        ) {
            $manager = (new IllustrationManager());
            $id = $manager->getCustomIconIdFromPrefixedString(
                $this->fields['illustration']
            );
            $manager->deleteCustomIllustrationFile($id);
        }
    }

    /**
     * Actions done after the UPDATE of the item in the database
     *
     * @param bool $history store changes history ? (default true)
     *
     * @return void
     **/
    public function post_updateItem($history = true)
    {
        if (count($this->updates) > 0) {
            UserMention::handleUserMentions($this);
        }

        // Clear filter on itemtype change
        if (
            $this instanceof FilterableInterface
            && $this->getItemtypeField() !== null
            && in_array($this->getItemtypeField(), $this->updates)
        ) {
            $this->deleteFilter();
        }
    }


    /**
     * Actions done before the ADD of the item in the database
     *
     * @since 10.0.3
     *
     * @return void
     */
    public function pre_addInDB() {}


    /**
    * Actions done before the UPDATE of the item in the database
    *
    * @return void
    **/
    public function pre_updateInDB() {}


    /**
     * Delete an item in the database.
     *
     * @param array<string,mixed> $input   the _POST vars returned by the item form when press delete
     * @param bool                $force   force deletion (default false)
     * @param bool                $history do history log ? (default true)
     *
     * @return bool true on success, false if the deletion has been refused for a business reason
     *              (`pre_deleteItem()`, cancellation by a plugin hook), or if the item to delete
     *              cannot be found.
     *
     * @throws DeleteException if the item cannot be deleted for a technical reason (read-only
     *                         replica, failed database query)
     * @throws PurgeException  if the item cannot be purged for a technical reason (read-only
     *                         replica, failed database query)
     */
    public function delete(array $input, $force = false, $history = true)
    {
        global $DB;

        $throw_on_refusal = $this->consumeThrowOnRefusal();

        if ($DB->isReplica()) {
            $message = \sprintf(
                'Cannot %s the %s #%s: the database is a read-only replica.',
                $force ? 'purge' : 'delete',
                static::class,
                $input[static::getIndexName()] ?? ''
            );
            throw $force
                ? new PurgeException($message, CrudException::getReadOnlyDatabaseUserMessage())
                : new DeleteException($message, CrudException::getReadOnlyDatabaseUserMessage());
        }

        $this->validation_errors = [];

        if (!$this->getFromDB($input[static::getIndexName()])) {
            return $this->refuse($this->getNotFoundRefusal($input), $throw_on_refusal);
        }

        // Force purge for templates / may not to be deleted / not dynamic lockable items
        if (
            $this->isTemplate()
            || !$this->maybeDeleted()
            // Do not take into account deleted field if maybe dynamic but not dynamic
            || ($this->useDeletedToLockIfDynamic()
              && !$this->isDynamic())
        ) {
            $force = true;
        }

        // Store input in the object to be available in all sub-method / hook
        $this->input = $input;

        if (isset($this->input['purge'])) {
            $this->input['_purge'] = $this->input['purge'];
            unset($this->input['purge']);
        } elseif ($force) {
            $this->input['_purge'] = 1;
            $this->input['_no_message'] ??= 1;
        }

        if (isset($this->input['delete'])) {
            $this->input['_delete'] = $this->input['delete'];
            unset($this->input['delete']);
        } elseif (!$force) {
            $this->input['_delete'] = 1;
            $this->input['_no_message'] ??= 1;
        }

        if (!isset($this->input['_no_history'])) {
            $this->input['_no_history'] = !$history;
        }

        if ($force && method_exists($this, 'pre_purgeInventory')) {
            $this->pre_purgeInventory();
        }

        // Purge
        if ($force) {
            Plugin::doHook(Hooks::PRE_ITEM_PURGE, $this);
        } else {
            Plugin::doHook(Hooks::PRE_ITEM_DELETE, $this);
        }

        try {
            if (!is_array($this->input)) {
                // $input clear by a hook to cancel delete
                throw new ValidationException(
                    \sprintf(
                        'Deletion of a %s cancelled by the %s hook.',
                        static::class,
                        $force ? Hooks::PRE_ITEM_PURGE : Hooks::PRE_ITEM_DELETE
                    )
                );
            }

            if (!$this->pre_deleteItem()) {
                throw new ValidationException(
                    \sprintf('Deletion of a %s refused by pre_deleteItem().', static::class)
                );
            }

            $db_error = null;
            try {
                $deleted = $this->deleteFromDB($force);
            } catch (QueryException|StatementException $e) {
                $deleted = false;
                $db_error = $e;
            }
            if (!$deleted) {
                $message = \sprintf(
                    'Cannot %s the %s #%s from the database.',
                    $force ? 'purge' : 'delete',
                    static::class,
                    $this->getID()
                );
                throw $force
                    ? new PurgeException($message, previous: $db_error)
                    : new DeleteException($message, previous: $db_error);
            }

            Webhook::raise('delete', $this);
            if ($force) {
                $this->addMessageOnPurgeAction();
                $this->post_purgeItem();
                if ($this instanceof CacheableListInterface) {
                    $this->invalidateListCache();
                }
                Plugin::doHook(Hooks::ITEM_PURGE, $this);
                Impact::clean($this);
            } else {
                $this->addMessageOnDeleteAction();

                if ($this->dohistory && $history) {
                    $changes = [
                        0,
                        '',
                        '',
                    ];
                    $logaction  = Log::HISTORY_DELETE_ITEM;
                    if (
                        $this->useDeletedToLockIfDynamic()
                        && $this->isDynamic()
                    ) {
                        $logaction = Log::HISTORY_LOCK_ITEM;
                    }

                    Log::history(
                        $this->fields["id"],
                        static::class,
                        $changes,
                        0,
                        $logaction
                    );
                }
                $this->post_deleteItem();
                if ($this instanceof CacheableListInterface) {
                    $this->invalidateListCache();
                }
                Plugin::doHook(Hooks::ITEM_DELETE, $this);
            }

            return true;
        } catch (ValidationException $e) {
            return $this->refuse($e, $throw_on_refusal);
        }
    }


    /**
     * Actions done after the DELETE (mark as deleted) of the item in the database
     *
     * @return void
     **/
    public function post_deleteItem() {}


    /**
     * Actions done after the PURGE of the item in the database
     *
     * @return void
     **/
    public function post_purgeItem() {}


    /**
     * Add a message on delete action
     *
     * @return void
     **/
    public function addMessageOnDeleteAction()
    {

        if (!$this->maybeDeleted()) {
            return;
        }

        $addMessAfterRedirect = false;
        if (isset($this->input['_delete'])) {
            $addMessAfterRedirect = true;
        }

        if (
            isset($this->input['_no_message'])
            || !$this->auto_message_on_action
        ) {
            $addMessAfterRedirect = false;
        }

        if ($addMessAfterRedirect) {
            $message = $this->formatSessionMessageAfterAction(__('Item successfully deleted'));
            Session::addMessageAfterRedirect($message);
        }
    }


    /**
     * Add a message on purge action
     *
     * @return void
     **/
    public function addMessageOnPurgeAction()
    {

        $addMessAfterRedirect = false;

        if (
            isset($this->input['_purge'])
            || isset($this->input['_delete'])
        ) {
            $addMessAfterRedirect = true;
        }

        if (isset($this->input['_purge'])) {
            $this->input['_no_message_link'] = true;
        }

        if (
            isset($this->input['_no_message'])
            || !$this->auto_message_on_action
        ) {
            $addMessAfterRedirect = false;
        }

        if ($addMessAfterRedirect) {
            $message = $this->formatSessionMessageAfterAction(__('Item successfully purged'));
            Session::addMessageAfterRedirect($message);
        }
    }


    /**
     * Actions done before the DELETE of the item in the database /
     * Maybe used to add another check for deletion
     *
     * @return bool true if item need to be deleted else false
     **/
    public function pre_deleteItem()
    {
        return true;
    }


    /**
     * Restore an item put in the trashbin in the database.
     *
     * @param array<string,mixed> $input   the _POST vars returned by the item form when press restore
     * @param bool                $history do history log ? (default true)
     *
     * @return bool true on success, false if the restoration has been cancelled by a plugin
     *              hook, or if the item to restore cannot be found.
     *
     * @throws RestoreException if the item cannot be restored for a technical reason (read-only
     *                          replica, failed database query)
     */
    public function restore(array $input, $history = true)
    {
        global $DB;

        $throw_on_refusal = $this->consumeThrowOnRefusal();

        if ($DB->isReplica()) {
            throw new RestoreException(
                \sprintf(
                    'Cannot restore the %s #%s: the database is a read-only replica.',
                    static::class,
                    $input[static::getIndexName()] ?? ''
                ),
                CrudException::getReadOnlyDatabaseUserMessage()
            );
        }

        $this->validation_errors = [];

        if (!$this->getFromDB($input[static::getIndexName()])) {
            return $this->refuse($this->getNotFoundRefusal($input), $throw_on_refusal);
        }

        if (isset($input['restore'])) {
            $input['_restore'] = $input['restore'];
            unset($input['restore']);
        } else {
            $this->input['_restore'] = 1;
            $this->input['_no_message'] ??= 1;
        }

        // Store input in the object to be available in all sub-method / hook
        $this->input = $input;
        Plugin::doHook(Hooks::PRE_ITEM_RESTORE, $this);
        if (!is_array($this->input)) {
            // $input clear by a hook to cancel restore
            return $this->refuse(
                new ValidationException(
                    \sprintf('Restoration of the %s #%s cancelled by the %s hook.', static::class, $this->getID(), Hooks::PRE_ITEM_RESTORE)
                ),
                $throw_on_refusal
            );
        }

        $db_error = null;
        try {
            $restored = $this->restoreInDB();
        } catch (QueryException|StatementException $e) {
            $restored = false;
            $db_error = $e;
        }
        if (!$restored) {
            throw new RestoreException(
                \sprintf('Cannot restore the %s #%s in the database.', static::class, $this->getID()),
                previous: $db_error
            );
        }

        $this->addMessageOnRestoreAction();

        if ($this->dohistory && $history) {
            $changes = [
                0,
                '',
                '',
            ];
            $logaction  = Log::HISTORY_RESTORE_ITEM;
            if (
                $this->useDeletedToLockIfDynamic()
                && $this->isDynamic()
            ) {
                $logaction = Log::HISTORY_UNLOCK_ITEM;
            }
            Log::history($this->input["id"], static::class, $changes, 0, $logaction);
        }

        $this->post_restoreItem();
        if ($this instanceof CacheableListInterface) {
            $this->invalidateListCache();
        }
        Plugin::doHook(Hooks::ITEM_RESTORE, $this);

        return true;
    }


    /**
     * Actions done after the restore of the item
     *
     * @return void
     **/
    public function post_restoreItem() {}


    /**
     * Add a message on restore action
     *
     * @return void
     **/
    public function addMessageOnRestoreAction()
    {

        $addMessAfterRedirect = false;
        if (isset($this->input['_restore'])) {
            $addMessAfterRedirect = true;
        }

        if (
            isset($this->input['_no_message'])
            || !$this->auto_message_on_action
        ) {
            $addMessAfterRedirect = false;
        }

        if ($addMessAfterRedirect) {
            $message = $this->formatSessionMessageAfterAction(__('Item successfully restored'));
            Session::addMessageAfterRedirect($message);
        }
    }


    /**
     * Reset fields of the item
     *
     * @return void
     **/
    public function reset()
    {
        $this->fields = [];
    }

    /**
     * Unglobalize the item : duplicate item and connections.
     *
     * @see Asset_PeripheralAsset::unglobalizeItem()
     * @return bool true on success, false on failure
     */
    public function unglobalize()
    {
        // Wrapper only to standardize the usage of form actions in generic forms
        return Asset_PeripheralAsset::unglobalizeItem($this);
    }

    /**
     * Have I the global right to add an item for the Object
     * May be overloaded if needed (ex Ticket)
     *
     * @param string $type itemtype of object to add
     *
     * @return bool
     **@since 0.83
     *
     */
    public function canAddItem(string $type): bool
    {
        if ($type === Document::class) {
            // "One write is enough". Stricter itemtypes (e.g. no document on a closed
            // ticket) override this method and keep their own rule.
            return $this->can($this->getID(), UPDATE)
                || (Session::haveRight(Document::$rightname, CREATE) && $this->can($this->getID(), READ));
        }

        return $this->can($this->getID(), UPDATE);
    }


    /**
     * Have I the right to "create" the Object
     *
     * Default is true and check entity if the objet is entity assign
     *
     * May be overloaded if needed
     *
     * @return bool
     **/
    public function canCreateItem(): bool
    {

        if (!$this->checkEntity($this->isTemplate() && $this->isRecursive())) {
            return false;
        }
        return true;
    }


    /**
     * Have I the right to "update" the Object
     *
     * Default is true and check entity if the objet is entity assign
     *
     * May be overloaded if needed
     **/
    public function canUpdateItem(): bool
    {

        if (!$this->checkEntity()) {
            return false;
        }
        return true;
    }


    /**
     * Have I the right to "delete" the Object
     *
     * Default is true and check entity if the objet is entity assign
     *
     * May be overloaded if needed
     *
     * @return bool
     **/
    public function canDeleteItem(): bool
    {

        if (!$this->checkEntity()) {
            return false;
        }
        return true;
    }


    /**
     * Have I the right to "purge" the Object
     *
     * Default is true and check entity if the objet is entity assign
     *
     * @return bool
     **@since 0.85
     *
     */
    public function canPurgeItem(): bool
    {

        if (!$this->checkEntity()) {
            return false;
        }

        // Can purge an object with Infocom only if can purge Infocom
        if (Infocom::canApplyOn($this)) {
            $infocom = new Infocom();

            if ($infocom->getFromDBforDevice(static::class, $this->fields['id'])) {
                return $infocom->canPurge();
            }
        }
        return true;
    }


    /**
     * Have I the right to "view" the Object
     * May be overloaded if needed
     *
     * @return bool
     **/
    public function canViewItem(): bool
    {

        if (!$this->checkEntity(true)) {
            return false;
        }

        // else : Global item
        return true;
    }


    /**
     * Have I right to see action button
     *
     * @param int $ID ID to check
     *
     * @return bool
     **@since 0.85
     *
     */
    public function canEdit($ID): bool
    {

        if ($this->maybeDeleted()) {
            return ($this->can($ID, CREATE)
                 || $this->can($ID, UPDATE)
                 || $this->can($ID, DELETE)
                 || $this->can($ID, PURGE));
        }
        return ($this->can($ID, CREATE)
              || $this->can($ID, UPDATE)
              || $this->can($ID, PURGE));
    }


    /**
     * @return bool
     */
    public function canRecurs()
    {

        if (
            $this->isEntityAssign()
            && $this->maybeRecursive()
        ) {
            if (
                static::canCreate()
                && Session::haveAccessToEntity($this->getEntityID())
            ) {
                // Can make recursive if recursive access to entity
                return Session::haveRecursiveAccessToEntity($this->getEntityID());
            }
        }
        return false;
    }

    /**
     * Can I change recursive flag to false
     * check if there is "linked" object in another entity
     *
     * May be overloaded if needed
     *
     * @return bool
     **/
    public function canUnrecurs()
    {
        global $CFG_GLPI, $DB;

        $ID  = $this->fields['id'];
        if (
            ($ID < 0)
            || !$this->fields['is_recursive']
        ) {
            return true;
        }

        $entities = getAncestorsOf('glpi_entities', $this->fields['entities_id']);
        $entities[] = $this->fields['entities_id'];
        $RELATION  = getDbRelations();

        if ($this instanceof CommonTreeDropdown) {
            $f = getForeignKeyFieldForTable(static::getTable());

            if (
                countElementsInTable(
                    static::getTable(),
                    [ $f => $ID, 'NOT' => [ 'entities_id' => $entities ]]
                ) > 0
            ) {
                return false;
            }
        }

        if (isset($RELATION[static::getTable()])) {
            foreach ($RELATION[static::getTable()] as $tablename => $fields) {
                if ($tablename[0] != '_') {
                    $or_criteria = [];
                    foreach ($fields as $field) {
                        // 1->N Relation
                        if (is_array($field)) {
                            // Relation based on 'itemtype'/'items_id' (polymorphic relationship)
                            if ($tablename === IPAddress::getTable() && in_array('mainitemtype', $field) && in_array('mainitems_id', $field)) {
                                // glpi_ipaddresses relationship that does not respect naming conventions
                                $itemtype_field = 'mainitemtype';
                                $items_id_field = 'mainitems_id';
                            } else {
                                $itemtype_matches = preg_grep('/^itemtype/', $field);
                                $items_id_matches = preg_grep('/^items_id/', $field);
                                $itemtype_field = reset($itemtype_matches);
                                $items_id_field = reset($items_id_matches);
                            }
                            $or_criteria[] = [
                                $tablename . "." . $itemtype_field => static::class,
                                $tablename . "." . $items_id_field => $this->getID(),
                            ];
                        } else {
                            // Relation based on single foreign key
                            $or_criteria[] = [
                                $tablename . "." . $field => $this->getID(),
                            ];
                        }
                    }
                    if (count($or_criteria) === 0) {
                        continue; // Empty fields mapping
                    }

                    $item_criteria = ['OR' => $or_criteria];

                    if ($DB->fieldExists($tablename, 'entities_id')) {
                        // 1->N Relation
                        if (
                            countElementsInTable(
                                $tablename,
                                [ $item_criteria, 'NOT' => [ 'entities_id' => $entities ]]
                            ) > 0
                        ) {
                            return false;
                        }
                    } else {
                        foreach ($RELATION as $othertable => $rel) {
                            // Search for a N->N Relation
                            if (
                                ($othertable != static::getTable())
                                && isset($rel[$tablename])
                            ) {
                                if ($DB->fieldExists($othertable, 'entities_id')) {
                                    foreach ($rel[$tablename] as $otherfield) {
                                        if (is_array($otherfield)) {
                                            // Relation based on 'itemtype'/'items_id' (polymorphic relationship)
                                            if ($tablename === IPAddress::getTable() && in_array('mainitemtype', $otherfield) && in_array('mainitems_id', $otherfield)) {
                                                // glpi_ipaddresses relationship that does not respect naming conventions
                                                $otheritemtype_field = 'mainitemtype';
                                                $otheritems_id_field = 'mainitems_id';
                                            } else {
                                                $otheritemtype_matches = preg_grep('/^itemtype/', $otherfield);
                                                $otheritems_id_matches = preg_grep('/^items_id/', $otherfield);
                                                $otheritemtype_field = reset($otheritemtype_matches);
                                                $otheritems_id_field = reset($otheritems_id_matches);
                                            }
                                            $fkey = [
                                                $tablename  => $otheritems_id_field,
                                                $othertable => 'id',
                                                [
                                                    'AND' => [$tablename . '.' . $otheritemtype_field => static::class],
                                                ],
                                            ];
                                        } else {
                                            // Relation based on single foreign key
                                            $fkey = [
                                                $tablename  => $otherfield,
                                                $othertable => 'id',
                                            ];
                                        }
                                        if (
                                            countElementsInTable(
                                                [$tablename, $othertable],
                                                [
                                                    $item_criteria,
                                                    'FKEY' => $fkey,
                                                    'NOT'  => [$othertable . '.entities_id' => $entities ],
                                                ]
                                            ) > '0'
                                        ) {
                                            return false;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        // Doc links to this item
        if (
            countElementsInTable(
                ['glpi_documents_items', 'glpi_documents'],
                ['glpi_documents_items.items_id' => $ID,
                    'glpi_documents_items.itemtype' => static::class,
                    'FKEY' => ['glpi_documents_items' => 'documents_id','glpi_documents' => 'id'],
                    'NOT'  => ['glpi_documents.entities_id' => $entities],
                ]
            ) > '0'
        ) {
            return false;
        }
        // TODO : do we need to check all relations in $RELATION["_virtual_device"] for this item

        // check connections between assets
        if (
            in_array(static::class, Asset_PeripheralAsset::getPeripheralHostItemtypes(), true)
            || in_array(static::class, $CFG_GLPI["directconnect_types"])
        ) {
            return Asset_PeripheralAsset::canUnrecursSpecif($this, $entities);
        }
        return true;
    }


    /**
     * check if this action can be done on this field of this item by massive actions
     *
     * @since 0.83
     *
     * @param string  $action name of the action
     * @param int $field  id of the field
     * @param string  $value  value of the field
     *
     * @return bool
     **/
    public function canMassiveAction($action, $field, $value)
    {
        if (static::maybeRecursive()) {
            if ($field === 'is_recursive' && (int) $value === 0) {
                return $this->canUnrecurs();
            }
        }
        return true;
    }

    /**
     * Display a 2 columns Footer for Form buttons
     * Close the form is user can edit
     *
     * @param array<string,mixed> $options array of possible options:
     *     - withtemplate : 1 for newtemplate, 2 for newobject from template
     *     - colspan for each column (default 2)
     *     - candel : set to false to hide "delete" button
     *     - canedit : set to false to hide all buttons
     *     - addbuttons : array of buttons to add
     *
     * @return void
     **/
    public function showFormButtons($options = [])
    {
        $params = [
            'colspan'      => 2,
            'withtemplate' => '',
            'candel'       => true,
            'canedit'      => true,
            'addbuttons'   => [],
            'formfooter'   => null,
        ];

        if (is_array($options) && count($options)) {
            foreach ($options as $key => $val) {
                $params[$key] = $val;
            }
        }

        echo "</table>";

        TemplateRenderer::getInstance()->display('components/form/buttons.html.twig', [
            'item'   => $this,
            'params' => $params,
        ]);

        echo "</div>"; //.asset
    }


    /**
     * Initialize item and check right before managing the edit form
     *
     * @param int                 $ID      ID of the item/template
     * @param array<string,mixed> $options Array of possible options:
     *     - withtemplate : 1 for newtemplate, 2 for newobject from template
     *
     * @return int|void value of withtemplate option (throw an exception if not enough rights)
     */
    public function initForm($ID, array $options = [])
    {

        if (
            isset($options['withtemplate'])
            && ($options['withtemplate'] == 2)
            && !static::isNewID($ID)
        ) {
            // Create item from template
            // Check right to create an item and read right on the template
            $this->checkGlobal(CREATE);
            $this->check($ID, READ);

            // Restore saved input or template data
            $input = $this->restoreInput($this->fields);

            // If entity assign force current entity to manage recursive templates
            if ($this->isEntityAssign()) {
                $input['entities_id'] = Session::getActiveEntity();
            }

            $input = $this->initObjectOnCreation($input);
        } elseif (static::isNewID($ID)) {
            // Check create right
            $this->checkGlobal(CREATE);

            // Restore saved input if available
            $input = $this->restoreInput($options);

            $input = $this->initObjectOnCreation($input);
        } else {
            // Existing item
            $this->check($ID, READ);
        }

        return ($options['withtemplate'] ?? '');
    }

    /**
     * Init object fields and fill default input fields.
     *
     * @param array<string, mixed>|null $input
     * @return array<string, mixed>|null
     */
    public function initObjectOnCreation(?array $input): ?array
    {
        if (!isset($this->fields['id'])) {
            // Only once
            $this->getEmpty();
        }

        if (is_array($input)) {
            $input = $this->addNeededInfoToInput($input);
            // Copy input field to allow getEntityID() to work
            // from entites_id field or from parent item ref
            foreach ($input as $key => $val) {
                if (isset($this->fields[$key])) {
                    $this->fields[$key] = $val;
                }
            }
        }

        return $input;
    }


    /**
     *
     * Display a 2 columns Header 1 for ID, 1 for recursivity menu
     * Open the form is user can edit
     *
     * @param array<string,mixed> $options array of possible options:
     *     - target for the Form
     *     - withtemplate : 1 for newtemplate, 2 for newobject from template
     *     - colspan for each column (default 2)
     *     - formoptions string (javascript p.e.)
     *     - canedit boolean edit mode of form ?
     *     - formtitle specific form title
     *     - noid Set to true if ID should not be append (eg. already done in formtitle)
     *     - header_toolbar Array of header toolbar elements (HTML code)
     *
     * @return void
     **/
    public function showFormHeader($options = [])
    {
        $params = [
            'target'         => $this->getFormURL(),
            'colspan'        => 2,
            'withtemplate'   => '',
            'formoptions'    => '',
            'canedit'        => true,
            'formtitle'      => null,
            'no_header'      => false,
            'noid'           => false,
            'header_toolbar' => [],
        ];

        if (is_array($options) && count($options)) {
            foreach ($options as $key => $val) {
                $params[$key] = $val;
            }
        }

        // Template case : clean entities data
        if (
            ($params['withtemplate'] == 2)
            && $this->isEntityAssign()
        ) {
            $this->fields['entities_id']  = Session::getActiveEntity();
        }

        // `header_toolbar` contains raw HTML and must only be provided by code.
        // Ignore it when the request carries it as $options is built from it.
        if (isset($_GET['header_toolbar']) || isset($_POST['header_toolbar'])) {
            $params['header_toolbar'] = [];
        }
        $header_toolbar = $params['header_toolbar'];
        unset($params['header_toolbar']);

        echo "<div class='asset'>";
        TemplateRenderer::getInstance()->display('components/form/header.html.twig', [
            'item'           => $this,
            'params'         => $params,
            'no_header'      => $params['no_header'],
            'header_toolbar' => $header_toolbar,
        ]);

        echo "<table class='tab_cadre_fixe'>";
        echo "<tr class='tab_bg_2'>";
        echo "<td class='center' colspan='" . ((int) $params['colspan'] * 2) . "'>";
    }

    public static function isNewID($ID)
    {
        // Default is empty of <0 may be overriden (for entity for example)
        return (empty($ID) || ($ID <= 0));
    }

    public function isNewItem()
    {

        if (isset($this->fields['id'])) {
            return static::isNewID($this->fields['id']);
        }
        return true;
    }

    #[Override]
    public function can($ID, int $right, ?array &$input = null, null &$reauth_needed = null): bool
    {
        if (Session::isInventory()) {
            $reauth_needed = false;
            return true;
        }

        // reauth - store reauth status in $is_user_reauthentication_needed, set it to $reauth_needed only if it's the sole missing requirement.
        $is_user_reauthentication_needed = static::isUserReauthenticationNeeded();
        $reauth_needed = false; // set to false until we are sure that the only missing criteria is the reauth

        /**
         * Returns the correct value for $allowed depending on $is_user_reauthentication_needed
         *
         * Core logic to respond with reauth and authorization is in this method
         *
         *
         * - allowed (legacy right management) :
         *   - 1. item type requires reauth : [can result: false (because item type requires reauth), reauth_needed : true]
         *   - 2. reauth not needed [true, false]
         * - not allowed :
         *   - 3. single case, because whether or not reauth is needed, no right is given : [false, false]
         *
         * @return array{bool, bool} first value is the allowed result, second value is reauth_needed
         */
        $allowed_against_reauth = static function (bool $allowed) use ($is_user_reauthentication_needed) {
            if (!$allowed) {
                // case 3 - not allowed
                return [false, false];
            }

            if ($is_user_reauthentication_needed) {
                // case 1 - allowed but $is_user_reauthentication_needed
                return [false, true];
            }

            // case 2 - allowed, no reauth_needed
            return [true, false];
        };

        // New item
        if (static::isNewID($ID)) {
            $input = $this->initObjectOnCreation($input);

            // Store to be available for others functions
            if (is_array($input)) {
                $this->input = $input;
            }

            $allowed = static::canCreate() && $this->canCreateItem();

            [$allowed, $reauth_needed] = $allowed_against_reauth($allowed);

            return $allowed;
        }

        // Existing item without id or $ID param not the same as this
        if (!isset($this->fields['id']) || ($this->fields['id'] != $ID)) {
            // Item not found : no right
            if (!$this->getFromDB($ID)) {
                [, $reauth_needed] = $allowed_against_reauth(false);
                return false;
            }
        }

        /* Hook to restrict user right on current item @since 9.2 */
        $this->right = $right;
        Plugin::doHook(Hooks::ITEM_CAN, $this);
        if ($this->right !== $right) {
            [, $reauth_needed] = $allowed_against_reauth(false);
            return false;
        }

        $this->right = null;

        // Share token session-based access (read-only)
        if (
            $right === READ
            && $this instanceof ShareableInterface
            && (new ShareTokenManager())->hasSessionAccess(static::class, $ID)
        ) {
            $reauth_needed = false;
            return true;
        }

        switch ($right) {
            case READ:
                $allowed = static::canView() && $this->canViewItem();
                [$allowed, $reauth_needed] = $allowed_against_reauth($allowed);
                break;

            case UPDATE:
                $allowed = static::canUpdate() && $this->canUpdateItem();
                [$allowed, $reauth_needed] = $allowed_against_reauth($allowed);
                break;

            case DELETE:
                $allowed = static::canDelete() && $this->canDeleteItem();
                [$allowed, $reauth_needed] = $allowed_against_reauth($allowed);
                break;

            case PURGE:
                $allowed = static::canPurge() && $this->canPurgeItem();
                [$allowed, $reauth_needed] = $allowed_against_reauth($allowed);
                break;

            case CREATE:
                $allowed = static::canCreate() && $this->canCreateItem();
                [$allowed, $reauth_needed] = $allowed_against_reauth($allowed);
                break;

            default:
                $reauth_needed = false;
                return false;
        }

        return $allowed;
    }

    /**
     * Check if submitted id match an existing item or indicate a new item
     *
     * @param int $id Given id
     *
     * @return bool
     */
    final public function checkIfExistOrNew($id): bool
    {
        return
            static::isNewID($id)
            || (
                isset($this->fields['id'])
                && $this->fields['id'] === $id
            )
            || $this->getFromDB($id)
        ;
    }

    /**
     * Check right on an item with block
     *
     * @param int                  $ID    ID of the item (-1 if new item)
     * @param int                  $right Right to check
     * @param ?array<string,mixed> $input array of input data (used for adding item) (default NULL)
     **/
    public function check($ID, int $right, ?array &$input = null): void
    {
        // Check item exists
        if (!$this->checkIfExistOrNew($ID)) {
            throw new NotFoundHttpException();
        }

        $require_reauth = null;
        if (!$this->can($ID, $right, $input, $require_reauth)) {
            if ($require_reauth) {
                self::redirectToReauthPrompt();
                // method exit - redirection processed
            }

            /** @var class-string<CommonDBTM> $itemtype */
            $itemtype = static::class;
            $right_name = Session::getRightNameForError($itemtype::$rightname, $right);
            $info = "User failed a can* method check for right $right ($right_name) on item Type: $itemtype ID: $ID";
            throw new AccessDeniedHttpException($info);
        }
    }

    /** @param int[] $entities_ids */
    public function isAccessibleFromEntities(array $entities_ids): bool
    {
        if (!$this->isEntityAssign()) {
            // Item does not have any entity so it is always visible.
            return true;
        }

        // Check if the item entity is in the list of given entities.
        if (in_array($this->getEntityID(), $entities_ids)) {
            return true;
        }

        // If the item is recursive, we also check if it is accessible from any
        // of the ancestors of the given entities.
        if (
            $this->maybeRecursive()
            && $this->fields['is_recursive']
            && in_array(
                $this->getEntityID(),
                getAncestorsOf("glpi_entities", $entities_ids),
            )
        ) {
            return true;
        }

        return false;
    }

    /**
     * Check if have right on this entity
     *
     * @param bool $recursive set true to accept recursive items of ancestors
     *                           of active entities (View case for example) (default false)
     * @since 0.85
     *
     * @return bool
     **/
    public function checkEntity($recursive = false)
    {

        // Is an item assign to an entity
        if ($this->isEntityAssign()) {
            // Can be recursive check
            if ($recursive && $this->maybeRecursive()) {
                return Session::haveAccessToEntity($this->getEntityID(), $this->isRecursive());
            }
            //  else : No recursive item         // Have access to entity
            return Session::haveAccessToEntity($this->getEntityID());
        }
        // else : Global item
        return true;
    }


    /**
     * Check global right on an object
     *
     * @param int $right Right to check
     *
     * @return void
     **/
    public function checkGlobal(int $right): void
    {
        $reauth_needed = null;
        $allowed = $this->canGlobal($right, $reauth_needed);

        if ($allowed) {
            return;
        }

        // not allowed because of missing reauth : redirect to reauth prompt
        if ($reauth_needed) {
            self::redirectToReauthPrompt();
        }

        // not allowed, no reauth needed
        /** @var class-string<CommonDBTM> $itemtype */
        $itemtype = static::class;
        $right_name = Session::getRightNameForError($itemtype::$rightname, $right);
        $info = "User failed a global can* method check for right $right ($right_name) on item Type: $itemtype";
        throw new AccessDeniedHttpException($info);
    }


    /**
     * Get global right on an object
     *
     * @param int  $right         Right to check: READ / UPDATE / CREATE / DELETE
     * @param null $reauth_needed always pass null. use reference to get reauth status. see @param-out tag.
     * @param-out bool $reauth_needed On true, it tells that soly a reauth is needed to perform action. On false, ignore it.
     *
     **/
    public function canGlobal(int $right, null &$reauth_needed = null): bool
    {
        $_reauth_needed = self::isUserReauthenticationNeeded();
        $reauth_needed = false;

        $allowed = match ($right) {
            READ => static::canView(),
            UPDATE => static::canUpdate(),
            CREATE => static::canCreate(),
            DELETE => static::canDelete(),
            PURGE => static::canPurge(),
            default => false,
        };

        if ($allowed) {
            if ($_reauth_needed) {
                $reauth_needed = true;

                return false;
            }
        }

        return $allowed;
    }


    /**
     * Get the ID of entity assigned to the object
     *
     * @return int ID of the entity
     **/
    public function getEntityID()
    {

        if ($this->isEntityAssign()) {
            return $this->fields["entities_id"];
        }
        return  -1;
    }

    /**
     * Can item type be assigned to an entity ?
     *
     * Notice the method name begins with 'is' but is releated to item type, not to an item (instance).
     *
     * @return bool
     **/
    public function isEntityAssign()
    {

        if (!array_key_exists('id', $this->fields)) {
            $this->getEmpty();
        }
        return array_key_exists('entities_id', $this->fields);
    }

    /**
     * Can item type be recursive ?
     *
     * @return bool
     **/
    public function maybeRecursive()
    {

        if (!array_key_exists('id', $this->fields)) {
            $this->getEmpty();
        }
        return array_key_exists('is_recursive', $this->fields);
    }

    /**
     * Is the item recursive ?
     *
     * @return bool
     **/
    public function isRecursive()
    {
        if ($this->maybeRecursive()) {
            return (bool) $this->fields["is_recursive"];
        }
        return false;
    }

    /**
     * Does itemtype supports soft deleted ?
     *
     * @return bool
     **/
    public function maybeDeleted()
    {
        if (!isset($this->fields['id'])) {
            $this->getEmpty();
        }
        return array_key_exists('is_deleted', $this->fields);
    }

    /**
     * Is item soft deleted ?
     *
     * @return bool
     **/
    public function isDeleted()
    {
        if ($this->maybeDeleted()) {
            return (bool) $this->fields["is_deleted"];
        }
        return false;
    }

    /**
     * Can item type be activated ?
     *
     * @since 9.2
     *
     * @return bool
     **/
    public function maybeActive()
    {

        if (!isset($this->fields['id'])) {
            $this->getEmpty();
        }
        return array_key_exists('is_active', $this->fields);
    }


    /**
     * Is the item active ?
     *
     * @since 9.2
     *
     * @phpstan-impure
     * @return bool
     **/
    public function isActive()
    {
        if ($this->maybeActive()) {
            return (bool) $this->fields["is_active"];
        }
        return true;
    }


    /**
     * Can the item type be a template ?
     *
     * @return bool
     **/
    public function maybeTemplate()
    {

        if (!isset($this->fields['id'])) {
            $this->getEmpty();
        }
        return isset($this->fields['is_template']);
    }


    /**
     * Is item a template ?
     *
     * @return bool
     **/
    public function isTemplate()
    {
        if ($this->maybeTemplate()) {
            return (bool) $this->fields["is_template"];
        }
        return false;
    }


    /**
     * Can the item type be dynamic ?
     *
     * @return bool
     **/
    public function maybeDynamic()
    {

        if (!isset($this->fields['id'])) {
            $this->getEmpty();
        }
        return array_key_exists('is_dynamic', $this->fields);
    }


    /**
     * Use deleted field in case of dynamic management to lock ?
     *
     * need to be overriden if object need to use standard deleted management (Computer...)
     *
     * @return bool
     **/
    public function useDeletedToLockIfDynamic()
    {
        return $this->maybeDynamic();
    }

    /**
     * Is item dynamic ?
     *
     * @return bool
     **/
    public function isDynamic()
    {
        if ($this->maybeDynamic()) {
            return (bool) $this->fields['is_dynamic'];
        }
        return false;
    }


    /**
     * Can item type be private ?
     *
     * @return bool
     **/
    public function maybePrivate()
    {

        if (!isset($this->fields['id'])) {
            $this->getEmpty();
        }
        return (array_key_exists('is_private', $this->fields)
              && array_key_exists('users_id', $this->fields));
    }


    /**
     * Is the item private ?
     *
     * @return bool
     **/
    public function isPrivate()
    {
        if ($this->maybePrivate()) {
            return (bool) $this->fields["is_private"];
        }
        return false;
    }

    /**
     * Can item type have a location ?
     *
     * @since 9.3
     *
     * @return bool
     */
    public function maybeLocated()
    {

        if (!array_key_exists('id', $this->fields)) {
            $this->getEmpty();
        }
        return array_key_exists('locations_id', $this->fields);
    }

    /**
     * Return the linked items (`Asset_PeripheralAsset` relations)
     *
     * @return array an array of linked items  like array('Computer' => array(1,2), 'Printer' => array(5,6))
     **/
    public function getLinkedItems()
    {
        return [];
    }


    /**
     * Return the count of linked items (`Asset_PeripheralAsset` relations)
     *
     * @return int number of linked items
     **/
    public function getLinkedItemsCount()
    {

        $linkeditems = $this->getLinkedItems();
        $nb          = 0;
        if (count($linkeditems)) {
            foreach ($linkeditems as $tab) {
                $nb += count($tab);
            }
        }
        return $nb;
    }


    /**
     * Return a field Value if exists
     *
     * Use it for display only.
     *
     * @param string $field field name
     *
     * @return mixed value of the field or NOT_AVAILABLE constant ('N/A') if it does not exist
     **/
    public function getField($field)
    {

        if (array_key_exists($field, $this->fields)) {
            return $this->fields[$field];
        }
        return NOT_AVAILABLE;
    }


    /**
     * Determine if a field exists
     *
     * @param string $field field name
     *
     * @return bool
     **/
    public function isField($field)
    {
        global $DB;

        if (static::$notable === true) {
            return false;
        }

        return array_key_exists($field, $DB->listFields(static::getTable()));
    }


    /**
     * Get comments of the Object
     *
     * @return string comments of the object in the current language (HTML)
     **/
    public function getComments()
    {
        $comment = "";
        $toadd   = [];
        if ($this->isField('completename')) {
            $toadd[] = [
                'name'  => __s('Complete name'),
                'value' => htmlescape((string) $this->getField('completename')),
            ];
        }

        if ($this->isField('serial')) {
            $toadd[] = [
                'name'  => __s('Serial number'),
                'value' => htmlescape((string) $this->getField('serial')),
            ];
        }

        if ($this->isField('otherserial')) {
            $toadd[] = [
                'name'  => __s('Inventory number'),
                'value' => htmlescape((string) $this->getField('otherserial')),
            ];
        }

        if ($this->isField('states_id') && !$this instanceof State) {
            $name = Dropdown::getDropdownName('glpi_states', $this->fields['states_id']);
            if ($name !== '') {
                $toadd[] = [
                    'name'  => __s('Status'),
                    'value' => htmlescape($name),
                ];
            }
        }

        if ($this->isField('locations_id') && !$this instanceof Location) {
            $name = Dropdown::getDropdownName("glpi_locations", $this->fields['locations_id']);
            if ($name !== '') {
                $toadd[] = [
                    'name'  => htmlescape(Location::getTypeName(1)),
                    'value' => htmlescape($name),
                ];
            }
        }

        if ($this->isField('users_id')) {
            $name = getUserName($this->fields['users_id']);
            if ($name !== '') {
                $toadd[] = [
                    'name'  => htmlescape(User::getTypeName(1)),
                    'value' => htmlescape($name),
                ];
            }
        }

        if ($this->isField('groups_id') && !$this instanceof Group) {
            $groups = $this->fields['groups_id'];
            if (!is_array($groups)) {
                $groups = [$groups];
            }
            foreach ($groups as $group) {
                $name = Dropdown::getDropdownName("glpi_groups", $group);
                if ((string) $name !== '') {
                    $toadd[] = [
                        'name'  => htmlescape(Group::getTypeName(1)),
                        'value' => htmlescape($name),
                    ];
                }
            }
        }

        if ($this->isField('users_id_tech')) {
            $name = getUserName($this->fields['users_id_tech']);
            if ($name !== '') {
                $toadd[] = [
                    'name'  => htmlescape(__('Technician in charge')),
                    'value' => htmlescape($name),
                ];
            }
        }

        if ($this->isField('contact')) {
            $toadd[] = [
                'name'  => __s('Alternate username'),
                'value' => htmlescape((string) $this->getField('contact')),
            ];
        }

        if ($this->isField('contact_num')) {
            $toadd[] = [
                'name'  => __s('Alternate username number'),
                'value' => htmlescape((string) $this->getField('contact_num')),
            ];
        }

        if (Infocom::canApplyOn($this)) {
            $infocom = new Infocom();
            if ($infocom->getFromDBforDevice(static::class, $this->fields['id'])) {
                $toadd[] = [
                    'name'  => __s('Warranty expiration date'),
                    'value' => Infocom::getWarrantyExpir(
                        $infocom->fields["warranty_date"],
                        $infocom->fields["warranty_duration"],
                        0,
                        true
                    ),
                ];
            }
        }

        if ($this instanceof CommonDropdown && $this->isField('comment')) {
            $toadd[] = [
                'name'  => __s('Comments'),
                'value' => nl2br(htmlescape((string) $this->getField('comment'))),
            ];
        }

        if (count($toadd)) {
            foreach ($toadd as $data) {
                // Do not use SPAN here
                $comment .= sprintf(
                    __s('%1$s: %2$s') . "<br>",
                    "<strong>" . $data['name'],
                    "</strong>" . $data['value']
                );
            }
        }

        if (!empty($comment)) {
            return Html::showToolTip($comment, ['display' => false]);
        }

        return $comment;
    }


    /**
     * Get field name used for name
     *
     * @return string
     **/
    public static function getNameField()
    {
        return 'name';
    }


    /**
     * Get field name used for completename
     *
     * @return string
     **/
    public static function getCompleteNameField()
    {
        return 'completename';
    }


    /**
     * Get raw completename of the object
     * Maybe overloaded
     *
     * @see CommonDBTM::getCompleteNameField
     *
     * @return string
     **/
    public function getRawCompleteName()
    {

        return $this->fields[static::getCompleteNameField()] ?? '';
    }

    /**
     * Get the name of the object
     *
     * @param array{complete?: bool, additional?: bool} $options array of options
     *    - complete     : boolean / display completename instead of name
     *    - additional   : boolean / display additional information
     *
     * @return string name of the object in the current language
     *
     * @see CommonDBTM::getRawCompleteName
     * @see CommonDBTM::getFriendlyName
     *
     * @since 11.0 `comments` option has been removed
     * @since 11.0 `icon` option has been removed
     **/
    public function getName($options = [])
    {
        $p = [
            'complete'   => false,
            'additional' => false,
        ];

        if (is_array($options)) {
            if (array_key_exists('comments', $options)) {
                trigger_error('`comments` options is now ignored in CommonDBTM::getName().', E_USER_WARNING);
            }
            if (array_key_exists('icon', $options)) {
                trigger_error('`icon` options is now ignored in CommonDBTM::getName().', E_USER_WARNING);
            }

            foreach ($options as $key => $val) {
                $p[$key] = $val;
            }
        }

        $name = '';
        if ($p['complete']) {
            $name = $this->getRawCompleteName();
        }
        if (empty($name)) {
            $name = $this->getFriendlyName();
        }

        if (strlen($name) != 0) {
            if ($p['additional']) {
                $pre = $this->getPreAdditionalInfosForName();
                if (!empty($pre)) {
                    $name = sprintf(__('%1$s - %2$s'), $pre, $name);
                }
                $post = $this->getPostAdditionalInfosForName();
                if (!empty($post)) {
                    $name = sprintf(__('%1$s - %2$s'), $name, $post);
                }
            }
            return $name;
        }
        return NOT_AVAILABLE;
    }


    /**
     * Get additional information to add before name
     *
     * @return string string to add
     **/
    public function getPreAdditionalInfosForName()
    {
        return '';
    }

    /**
     * Get additional information to add after name
     *
     * @return string string to add
     **/
    public function getPostAdditionalInfosForName()
    {
        return '';
    }


    /**
     * Get the name of the object with the ID if the config is set
     * Should Not be overloaded (overload getName() instead)
     *
     * @see CommonDBTM::getName
     *
     * @param array{complete?: bool, additional?: bool, forceid?: bool} $options array of options
     *    - complete     : boolean / display completename instead of name
     *    - additional   : boolean / display additional information
     *    - forceid      : boolean  override config and display item's ID (false by default)
     *
     * @return string name of the object in the current language
     *
     * @since 11.0 `comments` option has been removed
     * @since 11.0 `icon` option has been removed
     **/
    public function getNameID($options = [])
    {

        $p = [
            'complete'   => false,
            'additional' => false,
            'forceid'    => false,
        ];

        if (is_array($options)) {
            if (array_key_exists('comments', $options)) {
                trigger_error('`comments` options is now ignored in CommonDBTM::getName().', E_USER_WARNING);
            }
            if (array_key_exists('icon', $options)) {
                trigger_error('`icon` options is now ignored in CommonDBTM::getName().', E_USER_WARNING);
            }

            foreach ($options as $key => $val) {
                $p[$key] = $val;
            }
        }

        if (
            $p['forceid']
            || (
                isset($_SESSION['glpiis_ids_visible'])
                && $_SESSION['glpiis_ids_visible']
            )
        ) {
            $name = $this->getName($p);

            //TRANS: %1$s is a name, %2$s is ID
            $name = sprintf(__('%1$s (%2$s)'), $name, $this->getField('id'));

            return $name;
        }
        return $this->getName($options);
    }

    /**
     * Get the Search options for the given Type
     * If you want to work on search options, @see CommonDBTM::rawSearchOptions
     *
     * @return array an *indexed* array of search options
     *
     * @see https://glpi-developer-documentation.rtfd.io/en/master/devapi/search.html
     **/
    final public function searchOptions()
    {
        if (isset(self::$search_options_cache[static::class])) {
            return self::$search_options_cache[static::class];
        }

        self::$search_options_cache[static::class] = [];

        // Force usage of a new object, to be sure that the current object will not be altered.
        $self = new static();

        foreach ($self->rawSearchOptions() as $opt) {
            // FIXME Trigger a warning on invalid datatype (see `tests\units\Search::testSearchOptionsDatatype()`)

            $missingFields = [];
            if (!isset($opt['id'])) {
                $missingFields[] = 'id';
            }
            if (!isset($opt['name'])) {
                $missingFields[] = 'name';
            }
            if (count($missingFields) > 0) {
                throw new Exception(
                    vsprintf(
                        'Invalid search option in "%1$s": missing "%2$s" field(s). %3$s',
                        [
                            static::class,
                            implode('", "', $missingFields),
                            print_r($opt, true),
                        ]
                    )
                );
            }

            $optid = $opt['id'];
            unset($opt['id']);

            if (isset(self::$search_options_cache[static::class][$optid])) {
                $message = sprintf(
                    'Duplicate key `%s` (`%s`/`%s`) in `%s` search options.',
                    $optid,
                    self::$search_options_cache[static::class][$optid]['name'],
                    $opt['name'],
                    static::class
                );
                trigger_error($message, E_USER_WARNING);
            }

            self::$search_options_cache[static::class][$optid] = $opt;
        }

        return self::$search_options_cache[static::class];
    }


    /**
     * Provides search options configuration. Do not rely directly
     * on this, @see CommonDBTM::searchOptions instead.
     *
     * @since 9.3
     *
     * This should be overloaded in Class
     *
     * @return array<array<string, mixed>> a *not indexed* array of search options
     *
     * @see https://glpi-developer-documentation.rtfd.io/en/master/devapi/search.html
     */
    public function rawSearchOptions()
    {
        global $CFG_GLPI;

        $tab = [];

        $tab[] = [
            'id'   => 'common',
            'name' => __('Characteristics'),
        ];

        if ($this->isField('name')) {
            $tab[] = [
                'id'            => 1,
                'table'         => static::getTable(),
                'field'         => 'name',
                'name'          => __('Name'),
                'datatype'      => 'itemlink',
                'massiveaction' => false,
            ];
        }

        if ($this->isField('is_recursive')) {
            $tab[] = [
                'id'       => 86,
                'table'      => static::getTable(),
                'field'      => 'is_recursive',
                'name'       => __('Child entities'),
                'datatype'   => 'bool',
                'searchtype' => 'equals',
            ];
        }

        // Add asset URL search option for asset types
        $tab = array_merge($tab, BarcodeManager::rawSearchOptionsToAdd(get_class($this)));

        // add objectlock search options
        $tab = array_merge($tab, ObjectLock::rawSearchOptionsToAdd(get_class($this)));

        // Add project for assets
        $projects_itemtypes = $CFG_GLPI["project_asset_types"] ?? [];
        if (in_array(static::class, $projects_itemtypes)) {
            $tab = array_merge($tab, Project::rawSearchOptionsToAdd(static::class));
        }

        return $tab;
    }

    /**
     * Summary of getSearchOptionsToAdd
     * @since 9.2
     *
     * @param string $itemtype Item type, defaults to null
     *
     * @return array
     **/
    public static function getSearchOptionsToAdd($itemtype = null)
    {
        $options = [];

        $classname = static::class;
        $method_name = 'rawSearchOptionsToAdd';
        if (!method_exists($classname, $method_name)) {
            return $options;
        }

        if (defined('TU_USER') && $itemtype != null && is_a($itemtype, CommonDBTM::class, true)) {
            $item = new $itemtype();
            $all_options = $item->searchOptions();
        }

        foreach ($classname::$method_name($itemtype) as $opt) {
            // FIXME Trigger a warning on invalid datatype (see `tests\units\Search::testSearchOptionsDatatype()`)

            if (!isset($opt['id'])) {
                throw new Exception(static::class . ': invalid search option! ' . print_r($opt, true));
            }
            $optid = $opt['id'];
            unset($opt['id']);

            if (defined('TU_USER') && $itemtype != null) {
                if (isset($all_options[$optid])) {
                    $message = "Duplicate key $optid ({$all_options[$optid]['name']}/{$opt['name']}) in "
                    . self::class . " searchOptionsToAdd for $itemtype!";

                    trigger_error($message, E_USER_WARNING);
                }
            }

            foreach ($opt as $k => $v) {
                $options[$optid][$k] = $v;
                if (defined('TU_USER') && $itemtype != null) {
                    $all_options[$optid][$k] = $v;
                }
            }
        }

        return $options;
    }

    /**
     * Get all the massive actions available for the current class regarding given itemtype
     *
     * @param array      $actions    Array of the actions to update where the keys are the internal identifier for the action and the values are the displayed value.
     *          Displayed values may contain HTML code, so text data must be sanitized before returning them from this method.
     * @param string $itemtype   the type of the item for which we want the actions
     * @param bool    $is_deleted (default false)
     * @param ?CommonDBTM $checkitem  (default NULL)
     *
     * @return void (update is set inside $actions)
     **@since 0.85
     *
     */
    public static function getMassiveActionsForItemtype(
        array &$actions,
        $itemtype,
        $is_deleted = false,
        ?CommonDBTM $checkitem = null
    ) {}


    /**
     * Class-specific method used to show the fields to specify the massive action
     *
     * @since 0.85
     *
     * @param MassiveAction $ma the current massive action object
     *
     * @return bool false if parameters displayed ?
     **/
    public static function showMassiveActionsSubForm(MassiveAction $ma)
    {
        return false;
    }


    /**
     * Class specific execution of the massive action (new system) by itemtypes
     *
     * @since 0.85
     *
     * @param MassiveAction $ma   the current massive action object
     * @param CommonDBTM    $item the item on which apply the massive action
     * @param array         $ids  an array of the ids of the item on which apply the action
     *
     * @return void (direct submit to $ma object)
     **/
    public static function processMassiveActionsForOneItemtype(
        MassiveAction $ma,
        CommonDBTM $item,
        array $ids
    ) {}


    /**
     * Get the standard massive actions which are forbidden
     *
     * @since 0.84
     *
     * This should be overloaded in Class
     *
     * @return array an array of massive actions
     **/
    public function getForbiddenStandardMassiveAction()
    {
        return [];
    }


    /**
     * Get forbidden single action
     *
     * @since 9.5.0
     *
     * @return array
     **/
    public function getForbiddenSingleMassiveActions()
    {
        $excluded = [
            '*:update',
            '*:delete',
            '*:remove',
            '*:purge',
            '*:unlock',
        ];

        if (Infocom::canApplyOn($this)) {
            $ic = new Infocom();
            if ($ic->getFromDBforDevice(static::class, $this->fields['id'])) {
                $excluded[] = 'Infocom:activate';
            }
        }

        if (
            Toolbox::hasTrait(static::class, Clonable::class)
            && $this->isTemplate()
        ) {
            $excluded[] = '*:create_template';
        }

        return $excluded;
    }

    /**
     * Get actions which are forbidden for multiple items. These actions are only meant to be used on single items (from the item's form).
     * @return array
     */
    public function getForbiddenMultipleMassiveActions()
    {
        return [
            '*:create_template', // Only makes sense to create a template from a single item
        ];
    }

    /**
     * Get whitelisted single actions
     *
     * @since 9.5.0
     *
     * @return array
     **/
    public function getWhitelistedSingleMassiveActions()
    {
        global $CFG_GLPI;

        $actions = ['MassiveAction:add_transfer_list'];

        if (in_array(static::class, $CFG_GLPI['rackable_types'])) {
            $actions[] = 'Item_Rack:delete';
        }

        return $actions;
    }


    /**
     * Get the specific massive actions
     *
     * @since 0.84
     *
     * This should be overloaded in Class
     *
     * @param CommonDBTM $checkitem link item to check right (default NULL)
     *
     * @return array An array of massive actions where the keys are the internal identifier for the action and the values are the displayed value.
     *         Displayed values may contain HTML code, so text data must be sanitized before returning them from this method.
     **/
    public function getSpecificMassiveActions($checkitem = null)
    {
        global $CFG_GLPI, $DB;

        $actions = [];
        // test if current profile has rights to unlock current item type
        if (Session::haveRight(static::$rightname, UNLOCK)) {
            $actions['ObjectLock' . MassiveAction::CLASS_ACTION_SEPARATOR . 'unlock']
                        = _sx('button', 'Unlock items');
        }

        if (static::canUpdate()) {
            if ($DB->fieldExists(static::getTable(), 'entities_id') && !$this instanceof User) {
                MassiveAction::getAddTransferList($actions);
            }

            if ($checkitem === null || $checkitem->isNewItem() || !$checkitem->isTemplate()) {
                if (in_array(static::class, Appliance::getTypes(true))) {
                    $actions['Appliance' . MassiveAction::CLASS_ACTION_SEPARATOR . 'add_item']
                        = "<i class='" . htmlescape(Appliance::getIcon()) . "' aria-hidden='true'></i>" . _sx('button', 'Associate to an appliance');
                }

                if (in_array(static::class, $CFG_GLPI['rackable_types'])) {
                    $actions['Item_Rack' . MassiveAction::CLASS_ACTION_SEPARATOR . 'delete']
                        = "<i class='ti ti-server-off' aria-hidden='true'></i>" . _sx('button', 'Remove from a rack');
                }
            }
        }

        return $actions;
    }


    /**
     * Print out an HTML "<select>" for a dropdown
     *
     * This should be overloaded in Class
     *
     * @param array<string,mixed> $options @see Dropdown::show()
     *
     * @return string|false|int
     **/
    public static function dropdown($options = [])
    {
        /// TODO try to revert usage : Dropdown::show calling this function
        /// TODO use this function instead of Dropdown::show
        return Dropdown::show(static::class, $options);
    }


    /**
     * Return a search option by looking for a value of a specific field and maybe a specific table
     *
     * @param string $field the field in which looking for the value (for example : table, name, etc)
     * @param string $value the value to look for in the field
     * @param string $table the table (default '')
     *
     * @return array the search option array, or an empty array if not found
     **/
    public function getSearchOptionByField($field, $value, $table = '')
    {

        foreach ($this->searchOptions() as $id => $searchOption) {
            if (
                (isset($searchOption['linkfield']) && ($searchOption['linkfield'] == $value))
                || (isset($searchOption[$field]) && ($searchOption[$field] == $value))
            ) {
                if (
                    ($table == '')
                    || (($table != '') && ($searchOption['table'] == $table))
                ) {
                    // Set ID;
                    $searchOption['id'] = $id;
                    return $searchOption;
                }
            }
        }
        return [];
    }


    /**
     * Get search options
     *
     * @since 0.85
     *
     * @return array the search option array
     **/
    public function getOptions()
    {

        if (!$this->searchopt) {
            $this->searchopt = SearchOption::getOptionsForItemtype(static::class);
        }

        return $this->searchopt;
    }


    /**
     * Return a search option ID by looking for a value of a specific field and maybe a specific table
     *
     * @since 0.83
     *
     * @param string $field the field in which looking for the value (for example : table, name, etc)
     * @param string $value the value to look for in the field
     * @param string $table the table (default '')
     *
     * @return mixed the search option id, or -1 if not found
     **/
    public function getSearchOptionIDByField($field, $value, $table = '')
    {

        $tab = $this->getSearchOptionByField($field, $value, $table);
        return $tab['id'] ?? -1;
    }


    /**
     * Check float and decimal values
     *
     * @param bool $display display or not messages in and addAfterRedirect (true by default)
     *
     * @return void
     **/
    public function filterValues($display = true)
    {
        // MoYo : comment it because do not understand why filtering is disable
        // if (in_array('CommonDBRelation', class_parents($this))) {
        //    return true;
        // }
        //Type mismatched fields
        $fails = [];
        if (is_array($this->input) && count($this->input)) {
            foreach ($this->input as $key => $value) {
                $unset        = false;
                $regs         = [];
                $searchOption = $this->getSearchOptionByField('field', $key);

                if (
                    isset($searchOption['datatype'])
                    && (is_null($value) || ($value == '') || ($value == 'NULL'))
                ) {
                    switch ($searchOption['datatype']) {
                        case 'date':
                        case 'datetime':
                            // don't use $unset', because this is not a failure
                            $this->input[$key] = 'NULL';
                            break;
                    }
                } elseif (
                    isset($searchOption['datatype'])
                       && !is_null($value)
                       && ($value != '')
                       && ($value != 'NULL')
                ) {
                    switch ($searchOption['datatype']) {
                        case 'integer':
                        case 'count':
                        case 'number':
                        case 'decimal':
                            $value = str_replace(',', '.', $value);
                            if ($searchOption['datatype'] == 'decimal') {
                                $this->input[$key] = floatval(Toolbox::cleanDecimal($value));
                            } else {
                                $this->input[$key] = intval(Toolbox::cleanInteger($value));
                            }
                            if (!is_numeric($this->input[$key])) {
                                $unset = true;
                            }
                            break;

                        case 'bool':
                            if (!in_array($value, [0,1])) {
                                $unset = true;
                            }
                            break;

                        case 'ip':
                            $address = new IPAddress();
                            if (!$address->setAddressFromString($value)) {
                                $unset = true;
                            } elseif (!$address->is_ipv4()) {
                                $unset = true;
                            }
                            break;

                        case 'mac':
                            preg_match("/([0-9a-fA-F]{1,2}([:-]|$)){6}$/", $value, $regs);
                            if ($regs === []) {
                                $unset = true;
                            }
                            // Define the MAC address to lower to reduce complexity of SQL queries
                            $this->input[$key] = strtolower($value);
                            break;

                        case 'date':
                        case 'datetime':
                            // Date is already "reformat" according to getDateFormat()
                            $pattern  = "/^([0-9]{4})-([0-9]{1,2})-([0-9]{1,2})";
                            $pattern .= "([_][01][0-9]|2[0-3]:[0-5][0-9]:[0-5]?[0-9])?/";
                            preg_match($pattern, $value, $regs);
                            if ($regs === []) {
                                $unset = true;
                            }
                            break;

                        case 'itemtype':
                            //Want to insert an itemtype, but the associated class doesn't exists
                            if (!class_exists($value)) {
                                $unset = true;
                            }
                            break;

                        default:
                            //Plugins can implement their own checks
                            if (!$this->checkSpecificValues($searchOption['datatype'], $value)) {
                                $unset = true;
                            }
                            // Copy value if check have update it
                            $this->input[$key] = $value;
                            break;
                    }
                }

                if ($unset) {
                    $fails[] = $searchOption['name'];
                    unset($this->input[$key]);
                }
            }
        }
        if ($display && count($fails)) {
            //Display a message to indicate that one or more value where filtered
            //TRANS: %s is the list of the failed fields
            $message = sprintf(
                __('%1$s: %2$s'),
                __('At least one field has an incorrect value'),
                implode(',', $fails)
            );
            Session::addMessageAfterRedirect(htmlescape($message), false, INFO);
        }
    }


    /**
     * Add more check for values
     *
     * @param string $datatype datatype of the value
     * @param array  $value    value to check (pass by reference)
     *
     * @return bool true if value is ok, false if not
     **/
    public function checkSpecificValues($datatype, &$value)
    {
        return true;
    }


    /**
     * Get fields to display in the unicity error message
     *
     * @return array an array which contains field => label
     **/
    public function getUnicityFieldsToDisplayInErrorMessage()
    {

        return ['id'          => __('ID'),
            'serial'      => __('Serial number'),
            'entities_id' => Entity::getTypeName(1),
        ];
    }


    /**
     * @return array
     */
    public function getUnallowedFieldsForUnicity()
    {
        return ['alert', 'comment', 'date_mod', 'entities_id', 'id', 'is_recursive', 'items_id'];
    }


    /**
     * Build an unicity error message
     *
     * @param array $msgs    the string not translated to be display on the screen, or to be sent in a notification
     * @param array $unicity the unicity criterion that failed to match
     * @param array $doubles the items that are already present in DB
     *
     * @return string
     **/
    public function getUnicityErrorMessage($msgs, $unicity, $doubles)
    {

        $message = [];
        foreach ($msgs as $field => $value) {
            $searchOption = FieldUnicity::getSearchOptionForField($this, $field);
            $table = getTableNameForForeignKeyField($field);
            if ($table !== '') {
                $value = Dropdown::getDropdownName($table, $value);
            }
            $message[] = sprintf(__('%1$s = %2$s'), $searchOption['name'] ?? $field, $value);
        }

        if ($unicity['action_refuse']) {
            $message_text = htmlescape(sprintf(
                __('Impossible record for %s'),
                implode(' & ', $message)
            ));
        } else {
            $message_text = htmlescape(sprintf(
                __('Item successfully added but duplicate record on %s'),
                implode(' & ', $message)
            ));
        }
        $message_text .= '<br>' . __s('Other item exist');

        foreach ($doubles as $double) {
            if ($this instanceof CommonDBChild) {
                if ($this->getField($this::$itemtype)) {
                    $item = getItemForItemtype($double['itemtype']);
                } else {
                    $item = getItemForItemtype($this::$itemtype);
                }

                $item->getFromDB($double['items_id']);
            } else {
                $item = clone $this;
                $item->getFromDB($double['id']);
            }

            $double_text = '';
            if (Session::getLoginUserID(false) && $item->canView() && $item->canViewItem()) {
                $double_text = $item->getLink();
            }

            foreach ($this->getUnicityFieldsToDisplayInErrorMessage() as $key => $value) {
                $field_value = $item->getField($key);
                if ($field_value != NOT_AVAILABLE) {
                    if (getTableNameForForeignKeyField($key) != '') {
                        $field_value = Dropdown::getDropdownName(
                            getTableNameForForeignKeyField($key),
                            $field_value
                        );
                    }
                    $new_text = htmlescape(sprintf(__('%1$s: %2$s'), $value, $field_value));
                    if (empty($double_text)) {
                        $double_text = $new_text;
                    } else {
                        $double_text = sprintf(__s('%1$s - %2$s'), $double_text, $new_text);
                    }
                }
            }
            // Add information on item in trashbin
            if ($item->isDeleted()) {
                $double_text = sprintf(__s('%1$s - %2$s'), $double_text, __s('Item in the trashbin'));
            }

            $message_text .= "<br>[" . $double_text . "]";
        }
        return $message_text;
    }


    /**
     * Locked field names that cleanLockeds() will strip from this update.
     *
     * @return string[]
     */
    private function getLockedFieldsForUnicityCheck(): array
    {
        if (
            ($this->input['_skip_locks'] ?? false) === true
            || (isset($this->input['_transfer']) && !($this->input['_lock_updated_fields'] ?? false))
            || !$this->maybeDynamic()
            || !isset($this->input['is_dynamic'])
            || !$this->input['is_dynamic']
        ) {
            return [];
        }

        return (new Lockedfield())->getLockedNames(static::class, $this->fields['id']);
    }

    /**
     * Check field unicity before insert or update
     *
     * @param bool $add     true for insert, false for update (false by default)
     * @param array{unicity_error_message?: bool, add_event_on_duplicate?: bool, disable_unicity_check?: bool} $options array
     *
     * @return bool
     */
    public function checkUnicity($add = false, $options = [])
    {
        global $CFG_GLPI;

        $p = [
            'unicity_error_message'  => true,
            'add_event_on_duplicate' => true,
            'disable_unicity_check'  => false,
        ];

        if (is_array($options) && count($options)) {
            foreach ($options as $key => $value) {
                $p[$key] = $value;
            }
        }

        // Do not check for template
        if (
            (isset($this->input['is_template']) && $this->input['is_template']) // on add template
            || (isset($this->fields['is_template']) && $this->fields['is_template']) // on update template
        ) {
            return true;
        }

        $result = true;
        $this->unicity_errors = [];

        //Do not check unicity when creating infocoms or if checking is explicitly disabled
        if ($p['disable_unicity_check']) {
            return $result;
        }

        //Get all checks for this itemtype and this entity
        if (in_array(get_class($this), $CFG_GLPI["unicity_types"])) {
            $locked_fields = $add ? [] : $this->getLockedFieldsForUnicityCheck();

            // Get input entities if set / else get object one
            if ($this instanceof User) {
                $entities_id = 0; // Exception: user does not belong to an entity
            } elseif (in_array('entities_id', $locked_fields, true)) {
                // Locked entity: stays where it actually is, not where the input tries to move it.
                $entities_id = $this->fields['entities_id'];
            } elseif (isset($this->input['entities_id'])) {
                $entities_id = $this->input['entities_id'];
            } elseif (isset($this->fields['entities_id'])) {
                $entities_id = $this->fields['entities_id'];
            } else {
                $entities_id = 0;
                $message = 'Missing entity ID!';
                trigger_error($message, E_USER_WARNING);
            }

            $all_fields =  FieldUnicity::getUnicityFieldsConfig(get_class($this), $entities_id);

            foreach ($all_fields as $key => $fields) {
                //If there's fields to check
                if (!empty($fields) && !empty($fields['fields'])) {
                    $where    = [];
                    $continue = true;
                    $effective_values = [];
                    foreach (explode(',', $fields['fields']) as $field) {
                        // Locked field: check against the value that will actually remain stored.
                        $value = (isset($this->input[$field]) && in_array($field, $locked_fields, true))
                            ? ($this->fields[$field] ?? $this->input[$field])
                            : ($this->input[$field] ?? null);
                        $effective_values[$field] = $value;

                        if (
                            isset($this->input[$field]) //Field is set
                            //Standard field not null
                            && (((getTableNameForForeignKeyField($field) == '')
                            && ($value != ''))
                            //Foreign key and value is not 0
                            || ((getTableNameForForeignKeyField($field) != '')
                              && ($value > 0)))
                            && !Fieldblacklist::isFieldBlacklisted(
                                get_class($this),
                                $entities_id,
                                $field,
                                $value
                            )
                        ) {
                            $where[static::getTable() . '.' . $field] = $value;
                        } else {
                            $continue = false;
                        }
                    }

                    if (
                        $continue
                        && count($where)
                    ) {
                        // User default entity is not an ownership entity, see $entities_id above
                        if (!($this instanceof User)) {
                            $entities = $fields['entities_id'];
                            if ($fields['is_recursive']) {
                                $entities = getSonsOf('glpi_entities', $fields['entities_id']);
                            }
                            $where[] = getEntitiesRestrictCriteria(static::getTable(), '', $entities);
                        }

                        $tmp = clone $this;
                        if ($tmp->maybeTemplate()) {
                            $where['is_template'] = 0;
                        }

                        //If update, exclude ID of the current object
                        if (!$add) {
                            $where['NOT'] = [static::getTable() . '.id' => $this->input['id']];
                        }

                        $doubles = getAllDataFromTable(static::getTable(), $where + static::getSystemSQLCriteria());
                        if (count($doubles) > 0) {
                            $message = [];
                            if (
                                $p['unicity_error_message']
                                || $p['add_event_on_duplicate']
                            ) {
                                foreach (explode(',', $fields['fields']) as $field) {
                                    $message[$field] = $effective_values[$field];
                                }

                                $message_text = $this->getUnicityErrorMessage($message, $fields, $doubles);
                                if ($p['unicity_error_message']) {
                                    if (!$fields['action_refuse']) {
                                        $show_other_messages = ((bool) $fields['action_refuse']);
                                    } else {
                                        $show_other_messages = true;
                                    }
                                    Session::addMessageAfterRedirect(
                                        $message_text,
                                        true,
                                        ERROR,
                                        $show_other_messages
                                    );
                                }
                                if ($p['add_event_on_duplicate']) {
                                    Event::log(
                                        (!$add ? $this->fields['id'] : 0),
                                        get_class($this),
                                        4,
                                        'inventory',
                                        //TRANS: %1$s is the user login, %2$s the message
                                        sprintf(
                                            __('%1$s trying to add an item that already exists: %2$s'),
                                            $_SESSION["glpiname"],
                                            $message_text
                                        )
                                    );
                                }
                            }
                            if ($fields['action_refuse']) {
                                $result = false;
                                foreach (explode(',', $fields['fields']) as $field) {
                                    $this->unicity_errors[$field] = __('This value is already used');
                                }
                            }
                            if ($fields['action_notify']) {
                                $params = [
                                    'action_type' => $add,
                                    'action_user' => getUserName((int) Session::getLoginUserID()),
                                    'entities_id' => $entities_id,
                                    'itemtype'    => get_class($this),
                                    'date'        => Session::getCurrentTime(),
                                    'refuse'      => $fields['action_refuse'],
                                    'label'       => $message,
                                    'field'       => $fields,
                                    'double'      => $doubles,
                                ];
                                NotificationEvent::raiseEvent('refuse', new FieldUnicity(), $params);
                            }
                        }
                    }
                }
            }
        }

        return $result;
    }


    /**
     * Clean all infos which match some criteria
     *
     * @param array $crit    array of criteria (ex array('is_active'=>'1'))
     * @param bool  $force   force purge not on put in trashbin (default false)
     * @param bool  $history do history log ? (true by default)
     *
     * @return bool false if a deletion has been refused or there was nothing to delete (criteria
     *              did not match any entry)
     *
     * @throws DeleteException  if an item cannot be deleted for a technical reason. The remaining
     *                          items are then left untouched.
     * @throws PurgeException   if an item cannot be purged for a technical reason. The remaining
     *                          items are then left untouched.
     * @throws RuntimeException if an underlying database query fails
     **/
    public function deleteByCriteria($crit = [], $force = false, $history = true)
    {
        global $DB;

        $ok = false;
        if (is_array($crit) && (count($crit) > 0)) {
            $crit['FIELDS'] = [$this::getTable() => $this::getIndexName()];
            $crit['FROM'] = static::getTable();
            $ok = true;
            $iterator = $DB->request($crit);
            foreach ($iterator as $row) {
                if (!$this->delete($row, $force, $history)) {
                    $ok = false;
                }
            }
        }

        return $ok;
    }

    /**
     * get the Entity of an Item
     *
     * @param string  $itemtype item type
     * @param int $items_id id of the item
     *
     * @return int ID of the entity or -1
     **/
    public static function getItemEntity($itemtype, $items_id)
    {

        if (
            $itemtype
            && ($item = getItemForItemtype($itemtype))
        ) {
            if ($item->getFromDB($items_id)) {
                return $item->getEntityID();
            }
        }
        return -1;
    }


    /**
     * display a specific field value
     *
     * @param string                      $field   name of the field
     * @param string|array<string, mixed> $values  with the value to display or a Single value
     * @param array<string, mixed>        $options Array of options
     *
     * @return string the string to display
     **/
    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {

        if ($field == '_virtual_datacenter_position') {
            $static = new static();
            if ($static instanceof DCBreadcrumbInterface) {
                return $static::renderDcBreadcrumb($values['id']);
            }
        }

        return '';
    }


    /**
     * display a field using standard system
     *
     * @param int|string|array<string,mixed> $field_id_or_search_options id of the search option field
     *                                                             or field name
     *                                                             or search option array
     * @param mixed                $values                     value to display
     * @param array<string,mixed>  $options                    array of possible options:
     * Parameters which could be used in options array :
     *    - comments : boolean / is the comments displayed near the value (default false)
     *    - any others options passed to specific display method
     *
     * @return mixed the value to display
     */
    public function getValueToDisplay($field_id_or_search_options, $values, $options = [])
    {
        global $CFG_GLPI;

        $param = [
            'comments' => false,
            'html'     => false,
            'relative_dates' => false,
        ];
        foreach ($param as $key => $val) {
            if (!isset($options[$key])) {
                $options[$key] = $val;
            }
        }

        $searchoptions = [];
        if (is_array($field_id_or_search_options)) {
            $searchoptions = $field_id_or_search_options;
        } else {
            $searchopt = $this->searchOptions();

            // Get if id of search option is passed
            if (is_numeric($field_id_or_search_options)) {
                if (isset($searchopt[$field_id_or_search_options])) {
                    $searchoptions = $searchopt[$field_id_or_search_options];
                }
            } else { // Get if field name is passed
                $searchoptions = $this->getSearchOptionByField(
                    'field',
                    $field_id_or_search_options,
                    static::getTable()
                );
            }
        }

        $value = $values;

        if (count($searchoptions)) {
            $field = $searchoptions['field'];

            // Normalize option
            if (is_array($values)) {
                $value = $values[$field];
            } else {
                $values = [$field => $value];
            }

            if (isset($searchoptions['datatype'])) {
                $unit = '';
                if (isset($searchoptions['unit'])) {
                    $unit = $searchoptions['unit'];
                }

                switch ($searchoptions['datatype']) {
                    case "count":
                    case "number":
                        if (isset($searchoptions['toadd']) && isset($searchoptions['toadd'][$value])) {
                            return htmlescape($searchoptions['toadd'][$value]);
                        }
                        if ($options['html']) {
                            return htmlescape(Dropdown::getValueWithUnit($value, $unit));
                        }
                        return htmlescape($value);

                    case "decimal":
                        if ($options['html']) {
                            return htmlescape(Dropdown::getValueWithUnit($value, $unit, $CFG_GLPI["decimal_number"]));
                        }
                        return htmlescape($value);

                    case "string":
                    case "mac":
                    case "ip":
                        return htmlescape($value);

                    case "text":
                        if (isset($searchoptions['htmltext']) && $searchoptions['htmltext']) {
                            $value = RichText::getTextFromHtml($value);
                        }
                        $value = htmlescape($value);

                        return $options['html'] ? nl2br($value) : $value;

                    case "bool":
                        return htmlescape(Dropdown::getYesNo($value));

                    case "date":
                    case "date_delay":
                        if (isset($options['relative_dates']) && $options['relative_dates']) {
                            $dates = Html::getGenericDateTimeSearchItems(['with_time'   => true,
                                'with_future' => true,
                            ]);
                            return htmlescape($dates[$value]);
                        }
                        return htmlescape(
                            empty($value)
                                ? $value
                                : Html::convDate(Html::computeGenericDateTimeSearch($value, true))
                        );

                    case "datetime":
                        if (isset($options['relative_dates']) && $options['relative_dates']) {
                            $dates = Html::getGenericDateTimeSearchItems(['with_time'   => true,
                                'with_future' => true,
                            ]);
                            return htmlescape($dates[$value]);
                        }
                        return htmlescape(
                            empty($value)
                                ? $value
                                : Html::convDateTime(Html::computeGenericDateTimeSearch($value, false))
                        );

                    case "timestamp":
                        if (
                            ($value == 0)
                            && isset($searchoptions['emptylabel'])
                        ) {
                            return htmlescape($searchoptions['emptylabel']);
                        }
                        $withseconds = false;
                        if (isset($searchoptions['withseconds'])) {
                            $withseconds = $searchoptions['withseconds'];
                        }
                        return htmlescape(Html::timestampToString($value, $withseconds));

                    case "email":
                        if ($options['html']) {
                            return "<a href='mailto:" . htmlescape($value) . "'>" . htmlescape($value) . "</a>";
                        }
                        return htmlescape($value);

                    case "weblink":
                        $orig_link = trim($value);
                        if (!empty($orig_link) && Toolbox::isValidWebUrl($orig_link)) {
                            // strip begin of link
                            $link = preg_replace('/https?:\/\/(www[^\.]*\.)?/', '', $orig_link);
                            $link = preg_replace('/\/$/', '', $link);
                            if (Toolbox::strlen($link) > $CFG_GLPI["url_maxlength"]) {
                                $link = Toolbox::substr($link, 0, $CFG_GLPI["url_maxlength"]) . "...";
                            }
                            return "<a href=\"" . htmlescape(Toolbox::formatOutputWebLink($orig_link)) . "\" target='_blank'>"
                                . htmlescape($link)
                                . "</a>";
                        }
                        return "&nbsp;";

                    case "itemlink":
                        if ($searchoptions['table'] == static::getTable()) {
                            break;
                        }
                        //use dropdown per default

                        // no break
                    case "dropdown":
                        if (isset($searchoptions['toadd']) && isset($searchoptions['toadd'][$value])) {
                            return htmlescape($searchoptions['toadd'][$value]);
                        }
                        if (!is_numeric($value)) {
                            return htmlescape($value);
                        }

                        if (
                            ($value == 0)
                            && isset($searchoptions['emptylabel'])
                        ) {
                            return htmlescape($searchoptions['emptylabel']);
                        }

                        $user = new User();
                        if ($searchoptions['table'] == 'glpi_users') {
                            if (!$user->getFromDB($value)) {
                                return '';
                            }
                            if ($options['comments']) {
                                return $user->getLink() . '&nbsp;' . Html::showToolTip(
                                    $user->getInfoCard(),
                                    ['display' => false]
                                );
                            }
                            return htmlescape(getUserName($user->getID()));
                        }
                        $name = Dropdown::getDropdownName($searchoptions['table'], $value);
                        if ($options['comments']) {
                            $comments = Dropdown::getDropdownComments($searchoptions['table'], (int) $value);
                            return htmlescape($name) . '&nbsp;' . Html::showToolTip(
                                $comments,
                                ['display' => false]
                            );
                        }
                        return htmlescape($name);

                    case "itemtypename":
                        if ($obj = getItemForItemtype($value)) {
                            return htmlescape($obj->getTypeName(1));
                        }
                        break;

                    case "language":
                        $language = LanguageRegistry::tryGet($value ?? '');
                        if ($language !== null) {
                            return htmlescape($language->native_name);
                        }
                        return __s('Default value');
                }
            }
            // Get specific display if available
            $itemtype = getItemTypeForTable($searchoptions['table']);
            if (is_a($itemtype, CommonDBTM::class, true)) {
                $options['searchopt'] = $searchoptions;
                $specific = $itemtype::getSpecificValueToDisplay($field, $values, $options);
                if (!empty($specific)) {
                    return $specific;
                }
            }
        }

        return htmlescape($value);
    }

    /**
     * display a specific field selection system
     *
     * @param string                     $field   name of the field
     * @param string                     $name    name of the select (if empty use linkfield) (default '')
     * @param string|array<string,mixed> $values  with the value to select or a Single value (default '')
     * @param array<string,mixed>        $options aArray of options
     *
     * @return string the string to display
     */
    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        return '';
    }


    /**
     * Select a field using standard system
     *
     * @param int|string|array<string,mixed> $field_id_or_search_options id of the search option field
     *                                                             or field name
     *                                                             or search option array
     * @param string               $name                       name of the select (if empty use linkfield)
     *                                                         (default '')
     * @param mixed                $values                     default value to display
     *                                                         (default '')
     * @param array<string,mixed>  $options                    array of possible options:
     * Parameters which could be used in options array :
     *    - comments : boolean / is the comments displayed near the value (default false)
     *    - any others options passed to specific display method
     *
     * @return false|string the string to display
     */
    public function getValueToSelect($field_id_or_search_options, $name = '', $values = '', $options = [])
    {
        global $CFG_GLPI;

        $param = [
            'comments' => false,
            'html'     => false,
        ];
        foreach ($param as $key => $val) {
            if (!isset($options[$key])) {
                $options[$key] = $val;
            }
        }

        $searchoptions = [];
        if (is_array($field_id_or_search_options)) {
            $searchoptions = $field_id_or_search_options;
        } else {
            $searchopt = $this->searchOptions();

            // Get if id of search option is passed
            if (is_numeric($field_id_or_search_options)) {
                if (isset($searchopt[$field_id_or_search_options])) {
                    $searchoptions = $searchopt[$field_id_or_search_options];
                }
            } else { // Get if field name is passed
                $searchoptions = $this->getSearchOptionByField(
                    'field',
                    $field_id_or_search_options,
                    static::getTable()
                );
            }
        }

        $value  = $values;

        if (count($searchoptions)) {
            $field = $searchoptions['field'];
            // Normalize option
            if (is_array($values)) {
                $value = $values[$field];
            } else {
                $values = [$field => $value];
            }

            if (empty($name)) {
                $name = $searchoptions['linkfield'];
            }
            // If not set : set to specific
            if (!isset($searchoptions['datatype'])) {
                $searchoptions['datatype'] = 'specific';
            }

            $options['display'] = false;

            if (isset($options[$searchoptions['table'] . '.' . $searchoptions['field']])) {
                $options = array_merge(
                    $options,
                    $options[$searchoptions['table'] . '.' . $searchoptions['field']]
                );
            }

            switch ($searchoptions['datatype']) {
                case "count":
                case "number":
                case "integer":
                    $copytooption = ['min', 'max', 'step', 'toadd', 'unit'];
                    foreach ($copytooption as $key) {
                        if (isset($searchoptions[$key]) && !isset($options[$key])) {
                            $options[$key] = $searchoptions[$key];
                        }
                    }
                    $options['value'] = $value;
                    return Dropdown::showNumber($name, $options);

                case "decimal":
                    $copytooption = ['min', 'max', 'step'];
                    foreach ($copytooption as $key) {
                        if (isset($searchoptions[$key]) && !isset($options[$key])) {
                            $options[$key] = $searchoptions[$key];
                        }
                    }
                    $options['type'] = 'number';
                    $options['value'] = $value;
                    return Html::input($name, $options);
                case "mac":
                case "ip":
                case "string":
                case "email":
                case "weblink":
                    return Html::input($name, ['value' => $value]);

                case "text":
                    $is_htmltext = isset($searchoptions['htmltext']) && $searchoptions['htmltext'];
                    if ($is_htmltext) {
                        $value = RichText::getSafeHtml($value, true);
                    }

                    return Html::textarea(
                        [
                            'display'           => false,
                            'name'              => $name,
                            'value'             => $value,
                            'enable_fileupload' => false,
                            'enable_richtext'   => $is_htmltext,
                            // For now, this textarea is displayed only in the "update" massive action form, for fields
                            // corresponding to a search option having "htmltext" property.
                            // Uploaded images processing is not able to handle multiple use of same uploaded file, so until this is fixed,
                            // it is preferable to disable image pasting in rich text inside massive actions.
                            'enable_images'     => false,
                            'cols'              => 45,
                            'rows'              => 5,
                        ]
                    );

                case "bool":
                    return Dropdown::showYesNo($name, $value, -1, $options);

                case "color":
                    return Html::showColorField($name, $options);

                case "date":
                case "date_delay":
                    if (isset($options['relative_dates']) && $options['relative_dates']) {
                        if (isset($searchoptions['maybefuture']) && $searchoptions['maybefuture']) {
                            $options['with_future'] = true;
                        }
                        return Html::showGenericDateTimeSearch($name, $value, $options);
                    }
                    $copytooption = ['min', 'max', 'maybeempty', 'showyear'];
                    foreach ($copytooption as $key) {
                        if (isset($searchoptions[$key]) && !isset($options[$key])) {
                            $options[$key] = $searchoptions[$key];
                        }
                    }
                    $options['value'] = $value;
                    return Html::showDateField($name, $options);

                case "datetime":
                    if (isset($options['relative_dates']) && $options['relative_dates']) {
                        if (isset($searchoptions['maybefuture']) && $searchoptions['maybefuture']) {
                            $options['with_future'] = true;
                        }
                        $options['with_time'] = true;
                        return Html::showGenericDateTimeSearch($name, $value, $options);
                    }
                    $copytooption = ['mindate', 'maxdate', 'mintime', 'maxtime',
                        'maybeempty', 'timestep',
                    ];
                    foreach ($copytooption as $key) {
                        if (isset($searchoptions[$key]) && !isset($options[$key])) {
                            $options[$key] = $searchoptions[$key];
                        }
                    }
                    $options['value'] = $value;
                    return Html::showDateTimeField($name, $options);

                case "timestamp":
                    $copytooption = ['addfirstminutes', 'emptylabel', 'inhours',  'max', 'min',
                        'step', 'toadd', 'display_emptychoice',
                    ];
                    foreach ($copytooption as $key) {
                        if (isset($searchoptions[$key]) && !isset($options[$key])) {
                            $options[$key] = $searchoptions[$key];
                        }
                    }
                    $options['value'] = $value;
                    return Dropdown::showTimeStamp($name, $options);

                case "itemlink":
                    if (isset($options['itemlink_as_string']) && $options['itemlink_as_string']) {
                        // Do not use dropdown if wanted to select string value instead of ID
                        break;
                    }
                    //use dropdown case per default

                    // no break
                case "dropdown":
                    $copytooption     = ['condition', 'displaywith', 'emptylabel',
                        'right', 'toadd',
                    ];
                    $options['name']  = $name;
                    $options['value'] = $value;
                    foreach ($copytooption as $key) {
                        if (isset($searchoptions[$key]) && !isset($options[$key])) {
                            $options[$key] = $searchoptions[$key];
                        }
                    }
                    if (!isset($options['entity'])) {
                        $options['entity'] = Session::getActiveEntities();
                    }
                    $itemtype = $searchoptions['itemtype'] ?? getItemTypeForTable($searchoptions['table']);

                    return $itemtype::dropdown($options);

                case "right":
                    return Profile::dropdownRights(
                        Profile::getRightsFor($searchoptions['rightclass']),
                        $name,
                        $value,
                        ['multiple' => false,
                            'display'  => false,
                        ]
                    );

                case "itemtypename":
                    if (isset($searchoptions['itemtype_list'])) {
                        $options['types'] = $CFG_GLPI[$searchoptions['itemtype_list']];
                    }
                    $copytooption     = ['types'];
                    $options['value'] = $value;
                    foreach ($copytooption as $key) {
                        if (isset($searchoptions[$key]) && !isset($options[$key])) {
                            $options[$key] = $searchoptions[$key];
                        }
                    }
                    if (isset($options['types'])) {
                        return Dropdown::showItemTypes(
                            $name,
                            $options['types'],
                            $options
                        );
                    }
                    return false;

                case "language":
                    $copytooption = ['emptylabel', 'display_emptychoice'];
                    foreach ($copytooption as $key) {
                        if (isset($searchoptions[$key]) && !isset($options[$key])) {
                            $options[$key] = $searchoptions[$key];
                        }
                    }
                    $options['value'] = $value;
                    return Dropdown::showLanguages($name, $options);
            }
            // Get specific display if available
            $itemtype = $searchoptions['itemtype'] ?? getItemTypeForTable($searchoptions['table']);
            if ($item = getItemForItemtype($itemtype)) {
                $options['searchopt'] = $searchoptions;
                $specific = $item->getSpecificValueToSelect(
                    $searchoptions['field'],
                    $name,
                    $values,
                    $options
                );
                if (strlen($specific)) {
                    return $specific;
                }
            }
        }
        // default case field text
        return Html::input($name, ['value' => $value]);
    }

    /**
     * @param string  $itemtype Item type
     * @param string  $target   Target
     * @param bool $add      If true, displays the template list to select the template to use when creating an item. Otherwise, displays the list of templates with the options to add/delete templates.
     *
     * @return false|void
     */
    public static function listTemplates($itemtype, $target, $add = false)
    {
        global $DB;

        if (!($item = getItemForItemtype($itemtype))) {
            return false;
        }

        if (!$item->maybeTemplate()) {
            return false;
        }

        // Avoid to get old data
        $item->clearSavedInput();

        if (
            !$item::canView()
            && !$item::canCreate()
        ) {
            return false;
        }

        $request = [
            'FROM'   => $item::getTable(),
            'WHERE'  => [
                'is_template' => 1,
            ] + $item::getSystemSQLCriteria(),
            'ORDER'  => ['template_name'],
        ];

        if ($item->isEntityAssign()) {
            $request['WHERE'] += getEntitiesRestrictCriteria(
                $item::getTable(),
                'entities_id',
                Session::getActiveEntities(),
                $item->maybeRecursive()
            );
        }

        $iterator = $DB->request($request);
        $blank_params = (strpos($target, '?') ? '&' : '?') . "id=-1&withtemplate=2";
        $target_blank = $target . $blank_params;

        if ($add && count($iterator) === 0) {
            // if there are no templates, just use blank
            Html::redirect($target_blank);
        }

        $entries = [];
        $entity_cache = [];

        if ($add) {
            $entries[] = [
                'name' => '<a href="' . htmlescape($target_blank) . '">' . __s('Blank Template') . '</a>',
            ];
        }

        foreach ($iterator as $data) {
            $entry = [
                'id' => $data['id'],
            ];
            $templname = $data["template_name"];
            if ($_SESSION["glpiis_ids_visible"] || empty($data["template_name"])) {
                $templname = sprintf(__('%1$s (%2$s)'), $templname, $data["id"]);
            }
            if (!$add && $item::canCreate()) {
                $modify_params = (strpos($target, '?') ? '&' : '?') . "id=" . $data['id'] . "&withtemplate=1";
                $target_modify = $target . $modify_params;

                $entry['name'] = '<a href="' . htmlescape($target_modify) . '">' . htmlescape($templname) . '</a>';
                if (Session::isMultiEntitiesMode()) {
                    if (!isset($entity_cache[$data['entities_id']])) {
                        $entity_cache[$data['entities_id']] = Dropdown::getDropdownName('glpi_entities', $data['entities_id']);
                    }
                    $entity = Dropdown::getDropdownName('glpi_entities', $data['entities_id']);
                    $entry['entity'] = $entity;
                }
                $entry['can_delete'] = $item::canPurge() && $item->can($data['id'], PURGE);
            } else {
                $add_params = (strpos($target, '?') ? '&' : '?') . "id=" . $data['id'] . "&withtemplate=2";
                $target_add = $target . $add_params;
                $entry['name'] = '<a href="' . htmlescape($target_add) . '">' . htmlescape($templname) . '</a>';
            }
            $entries[] = $entry;
        }

        $twig_params = [
            'add_mode' => (bool) $add,
            'templates' => $entries,
            'target' => $target,
            'can_delete' => $item::canPurge(),
            'add_template' => $item::canCreate() && !$add,
            'target_create' => $target . (strpos($target, '?') ? '&id=-1&withtemplate=1' : '?id=-1&withtemplate=1'),
        ];

        TemplateRenderer::getInstance()->display('pages/assets/template_list.html.twig', $twig_params);
    }

    /**
     * Specificy a plugin itemtype for which entities_id and is_recursive should be forwarded
     *
     * @since 0.83
     *
     * @param string $for_itemtype change of entity for this itemtype will be forwarder
     * @param string $to_itemtype  change of entity will affect this itemtype
     *
     * @return void
     **/
    public static function addForwardEntity($for_itemtype, $to_itemtype)
    {
        self::$plugins_forward_entity[$for_itemtype][] = $to_itemtype;
    }

    /**
     * Is entity information forward To ?
     *
     * @param string $itemtype itemtype to check
     *
     * @return bool
     **/
    public static function isEntityForwardTo($itemtype)
    {
        if (in_array($itemtype, static::$forward_entity_to)) {
            return true;
        }
        // Fill forward_entity_to array with itemtypes coming from plugins
        if (
            isset(static::$plugins_forward_entity[static::class])
            && in_array($itemtype, static::$plugins_forward_entity[static::class], true)
        ) {
            return true;
        }
        return false;
    }

    /**
     * Get rights for an item _ may be overloaded by object
     *
     * @since 0.85
     *
     * @param string $interface (default 'central')
     *
     * @return ItemtypeRights array of rights to display
     **/
    public function getRights($interface = 'central')
    {
        $values = [
            CREATE  => __('Create'),
            READ    => __('Read'),
            UPDATE  => __('Update'),
            PURGE   => ['short' => __('Purge'),
                'long'  => _x('button', 'Delete permanently'),
            ],
        ];

        $values += ObjectLock::getRightsToAdd(get_class($this), $interface);

        if ($this->maybeDeleted()) {
            $values[DELETE] = [
                'short' => __('Delete'),
                'long'  => _x('button', 'Put in trashbin'),
            ];
        }
        if ($this->usenotepad) {
            $values[READNOTE] = [
                'short' => __('Read notes'),
                'long' => __("Read the item's notes"),
            ];
            $values[UPDATENOTE] = [
                'short' => __('Update notes'),
                'long' => __("Update the item's notes"),
            ];
        }

        return $values;
    }

    /**
     * Generate link(s).
     *
     * @since 9.1
     *
     * @param string        $link       original string content
     * @param CommonDBTM    $item       item used to make replacements
     * @param bool          $safe_url   indicates whether URL should be sanitized or not
     *
     * @return array of link contents (may have several when item have several IP / MAC cases)
     */
    public static function generateLinkContents($link, CommonDBTM $item, bool $safe_url = true)
    {
        return Link::generateLinkContents($link, $item, $safe_url);
    }

    /**
     * add files from a textarea (from $this->input['content'])
     * or a file input (from $this->input['_filename']) to an CommonDBTM object
     * create document if needed
     * create link from document to CommonDBTM object
     *
     * @since 9.2
     *
     * @param array<string,mixed> $input   Input data
     * @param array<string,mixed> $options array with those keys
     *                        - force_update (default false) update the content field of the object
     *                        - content_field (default content) the field who receive the main text
     *                                                          (with images)
     *                        - name (default filename) name of the HTML input containing files
     *                        - date  Date to set on document_items
     * @return array<string,mixed> the input param transformed
     **/
    public function addFiles(array $input, $options = [])
    {
        global $CFG_GLPI;

        $default_options = [
            'force_update'  => false,
            'content_field' => 'content',
            'name'          => array_key_exists('_filename', $input) ? 'filename' : ($options['content_field'] ?? 'content'),
            'date'          => null,
        ];
        $options = array_merge($default_options, $options);

        $uploadName = '_' . $options['name'];
        $tagUploadName = '_tag_' . $options['name'];
        $prefixUploadName = '_prefix_' . $options['name'];

        if (
            !isset($input[$uploadName])
            || (count($input[$uploadName]) === 0)
        ) {
            return $input;
        }
        $docadded     = [];
        $donotif      = $input['_donotif'] ?? 0;
        $disablenotif = $input['_disablenotif'] ?? 0;

        foreach ($input[$uploadName] as $key => $file) {
            $doc      = new Document();
            $docitem  = new Document_Item();
            $docID    = 0;
            $filename = GLPI_TMP_DIR . "/" . $file;
            $input2   = [];

            //If file tag is present
            if (
                isset($input[$tagUploadName])
                && !empty($input[$tagUploadName][$key])
            ) {
                $input['_tag'][$key] = $input[$tagUploadName][$key];
            }

            // Check if file is a pasted image (generated name pattern from fileupload.js)
            $is_pasted_image = preg_match('/image_paste\d+\.\w+$/', $file);

            // Only check tag presence for pasted images (they have image_paste prefix)
            // Files from file picker should always be attached regardless of tag presence
            if (
                $is_pasted_image
                && isset($input['_tag'][$key])
                && isset($input[$options['content_field']])
                && !str_contains($input[$options['content_field']], $input['_tag'][$key])
            ) {
                // Pasted image was deleted from editor before save - skip it
                if (file_exists($filename)) {
                    unlink($filename);
                }
                continue;
            }

            //retrieve entity
            $entities_id = Session::getActiveEntity();
            if (isset($this->fields["entities_id"])) {
                $entities_id = $this->fields["entities_id"];
            } elseif (isset($input['entities_id'])) {
                $entities_id = $input['entities_id'];
            } elseif (isset($input['_job']->fields['entities_id'])) {
                $entities_id = $input['_job']->fields['entities_id'];
            }

            //retrieve is_recursive
            $is_recursive = 0;
            if (isset($this->fields["is_recursive"])) {
                $is_recursive = $this->fields["is_recursive"];
            } elseif (isset($input['is_recursive'])) {
                $is_recursive = $input['is_recursive'];
            } elseif (isset($input['_job']->fields['is_recursive'])) {
                $is_recursive = $input['_job']->fields['is_recursive'];
            } elseif ($this instanceof CommonDBVisible) {
                // CommonDBVisible visibility restriction is unpredictable as
                // it may change over time, and can be related to dynamic profiles assignation.
                // Related documents have to be available on all entities.
                $is_recursive = 1;
            }

            // Check if document is blacklisted when importing via mail collector
            if ($input['_auto_import'] ?? false) {
                $blacklisted_doc = new Document();
                if (
                    $blacklisted_doc->getFromDBbyContent($entities_id, $filename)
                    && $blacklisted_doc->fields['is_blacklisted']
                ) {
                    // Document is blacklisted, skip attachment
                    continue;
                }
            }

            // Check for duplicate and availability (e.g. file deleted in _files)
            if ($doc->getDuplicateOf($entities_id, $filename)) {
                $docID = $doc->fields["id"];
                // File already exist, we replace the tag by the existing one
                if (
                    isset($input['_tag'][$key])
                    && ($docID > 0)
                    && isset($input[$options['content_field']])
                ) {
                    $input[$options['content_field']] = str_replace(
                        $input['_tag'][$key],
                        $doc->fields["tag"],
                        $input[$options['content_field']]
                    );
                    $docadded[$docID]['tag'] = $doc->fields["tag"];
                }
                if (!$doc->checkAvailability($filename)) {
                    $input2 = [
                        'id'                      => $docID,
                        '_only_if_upload_succeed' => 1,
                        '_filename'               => [$file],
                        'current_filepath'        => $filename,
                    ];
                    if (isset($this->input[$prefixUploadName][$key])) {
                        $input2[$prefixUploadName]  = [$this->input[$prefixUploadName][$key]];
                    }
                    $doc->update($input2);
                }
            } else {
                if ($this instanceof Ticket || (isset($input['_job']) && $input['_job'] instanceof Ticket)) {
                    if (isset($input['_job']) && $input['_job'] instanceof Ticket) {
                        $ticket_id = $input['_job']->getID();
                    } else {
                        $ticket_id = $this->getID();
                    }

                    //TRANS: Default document to files attached to tickets : %d is the ticket id
                    $input2["name"] = sprintf(__('Document Ticket %d'), $this->getID());
                    $input2["tickets_id"] = $ticket_id;
                    $input2['itemtype'] = Ticket::class;
                }

                if (isset($input['_tag'][$key])) {
                    // Insert image tag
                    $input2["tag"] = $input['_tag'][$key];
                }

                $input2["entities_id"]             = $entities_id;
                $input2["is_recursive"]            = $is_recursive;
                $input2["_only_if_upload_succeed"] = 1;
                $input2["_filename"]               = [$file];
                if (isset($this->input[$prefixUploadName][$key])) {
                    $input2[$prefixUploadName]  = [$this->input[$prefixUploadName][$key]];
                }
                $docID = $doc->add($input2);

                if (isset($input['_tag'][$key])) {
                    // Store image tag
                    $docadded[$docID]['tag'] = $doc->fields["tag"];
                }
            }

            if ($docID > 0) {
                // complete doc information
                $docadded[$docID]['data'] = sprintf(
                    __('%1$s - %2$s'),
                    $doc->fields["name"],
                    $doc->fields["filename"]
                );
                $docadded[$docID]['filepath'] = $doc->fields["filepath"];

                // add doc - item link
                $toadd = [
                    'documents_id'  => $docID,
                    '_do_notif'     => $donotif,
                    '_disablenotif' => $disablenotif,
                    'itemtype'      => static::class,
                    'items_id'      => $this->getID(),
                ];
                // Set date, needed if it differs from the creation date
                $toadd['date'] = $options['date'] ?? Session::getCurrentTime();

                if (isset($input['users_id'])) {
                    $toadd['users_id'] = $input['users_id'];
                }
                if (
                    isset($input[$options['content_field']])
                    && str_contains($input[$options['content_field']], $doc->fields["tag"])
                    && str_contains($doc->fields['mime'], 'image/')
                ) {
                    //do not display inline docs in timeline
                    $toadd['timeline_position'] = CommonITILObject::NO_TIMELINE;
                } else {
                    //get timeline_position from parent (followup  / task / doc)
                    if (isset($input['timeline_position'])) {
                        $toadd['timeline_position'] = $input['timeline_position'];
                    }
                }

                if (!$docitem->alreadyExists($toadd)) {
                    $docitem->add($toadd);
                }
            }
            // Only notification for the first New doc
            $donotif = false;
        }

        // manage content transformation
        if (isset($input[$options['content_field']])) {
            $input[$options['content_field']] = Toolbox::convertTagToImage(
                $input[$options['content_field']],
                $this,
                $docadded,
                $options['_add_link'] ?? true,
            );

            if (isset($this->input['_forcenotif'])) {
                $input['_forcenotif'] = $this->input['_forcenotif'];
                unset($input['_disablenotif']);
            }

            // force update of content on add process (we are in post_addItem function)
            if ($options['force_update']) {
                $this->fields[$options['content_field']] = $input[$options['content_field']];
                $this->updateInDB([$options['content_field']]);
            }
        }

        return $input;
    }

    /**
     * Get autofill mark for/from templates
     *
     * @param string               $field   Field name
     * @param array<string,mixed>  $options Withtemplate parameter
     * @param string                $value  Optional value (if field to check is not part of current itemtype)
     *
     * @return string
     */
    public function getAutofillMark($field, $options, $value = null)
    {
        $mark = '';
        $title = null;
        if ((int) $options['withtemplate'] === 1 && ($this->isTemplate() || $this->isNewItem())) {
            $title = __s('You can define an autofill template');
        } elseif ($this->isTemplate()) {
            if ($value === null) {
                $value = $this->fields[$field];
            }
            $len = Toolbox::strlen($value);
            if (
                $len > 8
                && Toolbox::substr($value, 0, 4) === '&lt;'
                && Toolbox::substr($value, $len - 4, 4) === '&gt;'
                && preg_match("/\\#{1,10}/", Toolbox::substr($value, 4, $len - 8))
            ) {
                $title = __s('Autofilled from template');
            } else {
                return '';
            }
        }
        if ($title !== null) {
            $mark = sprintf(
                '<span><i class="ti ti-wand" title="%1$s" aria-hidden="true"></i><span class="visually-hidden">%1$s</span></span>',
                $title
            );
        }
        return $mark;
    }

    /**
     * Manage business rules for assets
     *
     * @param int $condition the condition
     * @phpstan-param RuleAsset::ONADD|RuleAsset::ONUPDATE $condition
     *
     * @return void
     */
    private function assetBusinessRules(int $condition): void
    {
        global $CFG_GLPI;

        if ($this->input === false) {
            return;
        }

        if (array_key_exists('_skip_rules', $this->input) && $this->input['_skip_rules'] !== false) {
            return;
        }

        // Only process itemtype that are assets
        if (in_array(static::class, $CFG_GLPI['asset_types'], true)) {
            $ruleasset          = new RuleAssetCollection();
            $ruleasset->setEntity($this->input['entities_id'] ?? $this->fields['entities_id']);
            $input              = $this->input;
            $input['_itemtype'] = static::class;

            $user = new User();
            if (
                isset($input["users_id"]) && $input["users_id"] != 0
                && $user->getFromDB($input["users_id"])
            ) {
                $group_user  = new Group_User();
                $groups_user = $group_user->find(['users_id' => $input["users_id"]]);
                $input['_groups_id_of_user'] = [];
                foreach ($groups_user as $group) {
                    $item = new Group();
                    if (
                        $item->getFromDB($group['groups_id'])
                        && $item->fields['is_itemgroup'] == 1
                    ) {
                        $input['_groups_id_of_user'][] = $group['groups_id'];
                    }
                }
                $input['_locations_id_of_user']      = $user->fields['locations_id'];
                $input['_default_groups_id_of_user'] = $user->fields['groups_id'];
            }

            // If _auto is not defined : it's a manual process : set it's value to 0
            if (!isset($this->input['_auto'])) {
                $input['_auto'] = 0;
            }

            // The 'manufacturer' criterion is matched by its code, not by the 'manufacturers_id' field
            if (isset($input['manufacturers_id'])) {
                $input['manufacturer'] = $input['manufacturers_id'];
            }

            // Add last_inventory_update
            if (!isset($this->input['last_inventory_update']) && isset($this->fields['last_inventory_update'])) {
                $input['last_inventory_update'] = $this->fields['last_inventory_update'];
            }

            // Set the condition (add or update)
            $output = $ruleasset->processAllRules($input, [], [], [
                'condition' => $condition,
            ]);

            // If at least one rule has matched
            if (isset($output['_rule_process'])) {
                foreach ($output as $key => $value) {
                    if ($key === '_rule_process' || $key === '_no_rule_matches') {
                        continue;
                    }
                    // Add the rule output to the input array
                    $this->input[$key] = $value;
                }
            }
        }
    }

    /**
     * Ensure the relation would not create a circular parent-child relation.
     * @since 9.5.0
     * @param int    $items_id The ID of the item to evaluate.
     * @param int    $parents_id  The wanted parent of the specified item.
     * @return bool True if there is a circular relation.
     */
    public static function checkCircularRelation($items_id, $parents_id)
    {
        global $DB;

        $fk = static::getForeignKeyField();
        if ((int) $items_id === 0 || (int) $parents_id === 0 || !$DB->fieldExists(static::getTable(), $fk)) {
            return false;
        }

        $next_parent = $parents_id;
        while ($next_parent > 0) {
            if ((int) $next_parent === (int) $items_id) {
                // This item is a parent higher up
                return true;
            }
            $iterator = $DB->request([
                'SELECT' => [$fk],
                'FROM'   => static::getTable(),
                'WHERE'  => ['id' => $next_parent],
            ]);
            if ($iterator->count()) {
                $next_parent = $iterator->current()[$fk];
            } else {
                // Invalid parent
                return false;
            }
        }
        // No circular relations
        return false;
    }

    /**
     * Get incidents, request, changes and problem linked to this object
     *
     * @return array
     */
    public function getITILTickets(bool $count = false)
    {
        $ticket = new Ticket();
        $problem = new Problem();
        $change = new Change();

        $data = [
            'incidents' => iterator_to_array(
                $ticket->getActiveTicketsForItem(
                    get_class($this),
                    $this->getID(),
                    Ticket::INCIDENT_TYPE
                ),
                false
            ),
            'requests'  => iterator_to_array(
                $ticket->getActiveTicketsForItem(
                    get_class($this),
                    $this->getID(),
                    Ticket::DEMAND_TYPE
                ),
                false
            ),
            'changes'   => iterator_to_array(
                $change->getActiveChangesForItem(
                    get_class($this),
                    $this->getID()
                ),
                false
            ),
            'problems'  => iterator_to_array(
                $problem->getActiveProblemsForItem(
                    get_class($this),
                    $this->getID()
                ),
                false
            ),
        ];

        if ($count) {
            $data['count'] = count($data['incidents'])
            + count($data['requests'])
            + count($data['changes'])
            + count($data['problems']);
        }

        return $data;
    }

    /** @return string */
    public static function getIcon()
    {
        // Generic icon that is not visible, but still takes up space to allow proper alignment in lists
        return "ti ti-square bs-invisible";
    }

    /**
     * Get friendly name by items id
     * The purpose of this function is to try to access the friendly name
     * without having to read the object from the database
     *
     * @since 9.5
     *
     * @param int $id
     *
     * @return string Friendly name of the object
     */
    public static function getFriendlyNameById($id)
    {
        $item = new static();
        $item->getFromDB($id);
        return $item->getFriendlyName();
    }

    /**
     * Return the computed friendly name and set the cache.
     *
     * @since 9.5
     *
     * @return string
     */
    final public function getFriendlyName()
    {
        return $this->computeFriendlyName();
    }

    /**
     * Compute the friendly name of the object
     *
     * @since 9.5
     *
     * @return string
     */
    protected function computeFriendlyName()
    {
        return $this->fields[static::getNameField()] ?? '';
    }

    /**
     * Retrieve an item from the database
     *
     * @param int|null $id ID of the item to get
     *
     * @return static|false
     */
    public static function getById(?int $id)
    {
        if (is_null($id)) {
            return false;
        }

        $item = new static();

        if (!$item->getFromDB($id)) {
            return false;
        }

        return $item;
    }

    /**
     * Retrieve multiple items from the database
     *
     * @param int[] $ids
     *
     * @return static[]
     */
    public static function getByIds(array $ids): array
    {
        $items = [];

        foreach ($ids as $id) {
            if (!is_numeric($id)) {
                continue;
            }

            $item = static::getById((int) $id);
            if (!$item) {
                continue;
            }

            $items[] = $item;
        }

        return $items;
    }

    /**
     * Correct entity id if needed when cloning a template
     *
     * @param array   $data
     * @param int $parent_id
     * @param string  $parent_itemtype
     *
     * @return array
     */
    public static function checkTemplateEntity(
        array $data,
        $parent_id,
        $parent_itemtype
    ) {
        // No entity field -> no modification needed
        if (!isset($data['entities_id'])) {
            return $data;
        }

        // If the entity used in the template in not allowed for our current user,
        // fallback to the parent template entity
        if (!Session::haveAccessToEntity($data['entities_id'])) {
            // Load parent
            $parent = getItemForItemtype($parent_itemtype);

            if (!$parent->getFromDB($parent_id)) {
                // Can't load parent -> no modification
                return $data;
            }

            $data['entities_id'] = $parent->getEntityID();
        }

        return $data;
    }

    /**
     * Friendly names may uses multiple fields (e.g user: first name + last name)
     * Return the computed criteria to use in a WHERE clause.
     *
     * @param string $filter
     * @return array
     */
    public static function getFriendlyNameSearchCriteria(string $filter): array
    {
        $table      = static::getTable();
        $name_field = static::getNameField();
        $filter     = strtolower($filter);

        return [
            'RAW' => [
                (string) QueryFunction::lower(new QueryIdentifier("$table.$name_field")) => ['LIKE', "%$filter%"],
            ],
        ];
    }

    /**
     * Friendly names may uses multiple fields (e.g user: first name + last name)
     * Return the computed field name to use in a SELECT clause.
     *
     * @param string $alias
     * @return mixed
     */
    public static function getFriendlyNameFields(string $alias = "name")
    {
        $table = static::getTable();
        $name_field = static::getNameField();

        return "$table.$name_field AS $alias";
    }

    /**
     * Get non logged fields
     *
     * @return array
     */
    public function getNonLoggedFields(): array
    {
        return [];
    }

    /**
     * Returns model class, or null if item has no model class.
     *
     * @return class-string<CommonDBTM>|null
     */
    public function getModelClass(): ?string
    {
        $model_class = static::class . 'Model';
        if (!is_a($model_class, self::class, true)) {
            return null;
        }

        $model_fk = $model_class::getForeignKeyField();
        return $this->isField($model_fk) ? $model_class : null;
    }

    public function getModelClassInstance(): CommonDBTM
    {
        $model_class = $this->getModelClass();
        if (is_a($model_class, CommonDBTM::class, true)) {
            return new $model_class();
        }

        throw new RuntimeException(sprintf(
            'Model class "%s" does not exist or is not a valid CommonDBTM.',
            $model_class
        ));
    }


    /**
     * Returns model class foreign key field name, or null if item has no model class.
     *
     * @return string|null
     */
    public function getModelForeignKeyField(): ?string
    {
        $model_class = $this->getModelClass();
        return $model_class !== null ? $model_class::getForeignKeyField() : null;
    }

    /**
     * Returns type class, or null if item has no type class.
     *
     * @return class-string<CommonDBTM>|null
     */
    public function getTypeClass(): ?string
    {
        $type_class = static::class . 'Type';
        if (!is_a($type_class, self::class, true)) {
            return null;
        }

        $type_fk = $type_class::getForeignKeyField();
        return $this->isField($type_fk) ? $type_class : null;
    }

    /**
     * Returns type class foreign key field name, or null if item has no type class.
     *
     * @return string|null
     */
    public function getTypeForeignKeyField(): ?string
    {
        $type_class = $this->getTypeClass();
        return $type_class !== null ? $type_class::getForeignKeyField() : null;
    }

    /**
     * @param array $picture_fields
     * @return bool
     * @used-by templates/generic_show_form.html.twig
     */
    public function hasItemtypeOrModelPictures(array $picture_fields = ['picture_front', 'picture_rear', 'pictures']): bool
    {
        foreach ($picture_fields as $picture_field) {
            if ($this->isField($picture_field)) {
                if ($picture_field === 'pictures') {
                    $urls = importArrayFromDB($this->fields[$picture_field]);
                    if (!empty($urls)) {
                        return true;
                    }
                } elseif (!empty($this->fields[$picture_field])) {
                    return true;
                }
            }
        }

        $model_class = $this->getModelClass();
        if (!is_a($model_class, CommonDBTM::class, true)) {
            return false;
        }

        $model = new $model_class();
        $model_fkey = $model_class::getForeignKeyField();
        if (
            !isset($this->fields[$model_fkey])
            || $this->fields[$model_fkey] <= 0
            || !$model->getFromDB(($this->fields[$model_fkey]))
        ) {
            return false;
        }

        foreach ($picture_fields as $picture_field) {
            if ($model->isField($picture_field)) {
                if ($picture_field === 'pictures') {
                    $urls = importArrayFromDB($model->fields[$picture_field]);
                    if (!empty($urls)) {
                        return true;
                    }
                } elseif (!empty($model->fields[$picture_field])) {
                    return true;
                }
            }
        }

        return false;
    }

    public function getItemtypeOrModelPicture(string $picture_field = 'picture_front', array $params = []): array
    {
        $p = [
            'thumbnail_w'  => 'auto',
            'thumbnail_h'  => 'auto',
        ];
        $p = array_replace($p, $params);

        $urls = [];
        $itemtype = static::class;
        $pictures = [];
        $clearable = false;

        if ($this->isField($picture_field)) {
            if ($picture_field === 'pictures') {
                $urls = importArrayFromDB($this->fields[$picture_field]);
            } else {
                $urls = [$this->fields[$picture_field]];
            }
            $clearable = static::canUpdate();
        } else {
            $model_class = $this->getModelClass();
            if (is_a($model_class, CommonDBTM::class, true)) {
                $model = new $model_class();
                if (!$model->isField($picture_field)) {
                    return [];
                }

                $fk = $model::getForeignKeyField();
                if ($model->getFromDB(($this->fields[$fk]) ?? 0)) {
                    if ($picture_field === 'pictures') {
                        $urls = importArrayFromDB($model->fields[$picture_field]);
                    } else {
                        $urls = [$model->fields[$picture_field]];
                    }
                }
            }
        }

        foreach ($urls as $url) {
            if (!empty($url)) {
                $resolved_url = Toolbox::getPictureUrl($url);
                $src_file = GLPI_PICTURE_DIR . '/' . $url;
                if (file_exists($src_file)) {
                    $size = getimagesize($src_file);
                    $pictures[] = [
                        'src'             => $resolved_url,
                        'w'               => $size[0],
                        'h'               => $size[1],
                        'clearable'       => $clearable,
                        '_is_model_img'   => isset($model),
                    ] + $p;
                } else {
                    $owner_type = isset($model) ? $model::class : $itemtype;
                    $owner_id = isset($model) ? $model->getID() : $this->getID();

                    trigger_error(
                        "The picture '{$src_file}' referenced by the {$owner_type} with ID {$owner_id} does not exist",
                        E_USER_WARNING
                    );
                }
            }
        }

        return $pictures;
    }

    /**
     * @return MassiveAction
     * @throws Exception
     * @used-by templates/components/form/single-action.html.twig
     */
    public function getMassiveActionsForItem(): MassiveAction
    {
        $params = [
            '_from_single_item' => true,
            'item' => [
                static::class => [
                    $this->fields['id'] => 1,
                ],
            ],
        ];
        if ($this->isEntityAssign()) {
            $params['entity_restrict'] = $this->getEntityID();
        }

        return new MassiveAction($params, [], 'initial', $this->getID());
    }

    /**
     * Check whether actions are allowed for given item.
     */
    public static function isMassiveActionAllowed(int $items_id): bool
    {
        return true;
    }

    /**
     * Automatically update 1-N links tables for the current item.
     *
     * @param string $commondb_relation Valid class extending CommonDBRelation
     * @param string $field             Target field in the item input
     * @param array  $extra_input       Fixed value to be used when searching
     *                                  for existing values or inserting new ones
     *
     * @return void
     */
    protected function update1NTableData(
        string $commondb_relation,
        string $field,
        array $extra_input = []
    ): void {
        // Check $commondb_connexity parameter
        if (!is_a($commondb_relation, CommonDBRelation::class, true)) {
            $error = "$commondb_relation is not a CommonDBRelation item";
            throw new InvalidArgumentException($error);
        }

        $commondb_relation = new $commondb_relation();

        // Compute which item is item_1 and item_2
        $relation_position = $commondb_relation::getMemberPosition(static::class);
        if ($relation_position === 1) {
            $item_1_fk = $commondb_relation::$items_id_1;
            $item_1_id = $this->getID();
            $item_2_fk = $commondb_relation::$items_id_2;
        } elseif ($relation_position === 2) {
            $item_1_fk = $commondb_relation::$items_id_2;
            $item_1_id = $this->getID();
            $item_2_fk = $commondb_relation::$items_id_1;
        } else {
            $error = static::class . " is not part of the " . get_class($commondb_relation) . " relation";
            throw new InvalidArgumentException($error);
        }

        // Get input value
        $input_value = $this->input[$field] ?? null;

        if ($input_value === '') {
            $input_value = [];
        }

        // See dropdownField twig macro, needed for empty values as an empty
        // array won't be sent in the HTML form
        $input_defined = (bool) ($this->input["_{$field}_defined"] ?? false);

        // Load existing value
        $existing_relations = $commondb_relation->find(
            array_merge($extra_input, [
                $item_1_fk => $item_1_id,
            ])
        );

        // Case 1: no updates -> do nothing
        if ($input_value === null && !$input_defined) {
            return;
        }

        // Case 2: input was emptied -> remove all values
        if (
            ($input_value === null && $input_defined)
            || (is_array($input_value) && ! count($input_value))
        ) {
            foreach ($existing_relations as $relation) {
                $success = $commondb_relation->delete([
                    'id' => $relation['id'],
                ]);
                if (!$success) {
                    $warning = "Failed to delete " . get_class($commondb_relation);
                    trigger_error($warning, E_USER_WARNING);
                }
            }
            return;
        }

        // Case 3: input was maybe modified -> delete missing values and add new ones
        foreach ($existing_relations as $relation) {
            $item_2_id = $relation[$item_2_fk];
            // Delete missing value
            if (!in_array($item_2_id, $input_value)) {
                $success = $commondb_relation->delete([
                    'id' => $relation['id'],
                ]);
                if (!$success) {
                    $warning = "Failed to delete " . get_class($commondb_relation);
                    trigger_error($warning, E_USER_WARNING);
                }
            }
        }

        // Get existing values
        $item_2_ids_db = array_column($existing_relations, $item_2_fk);

        // Add new values
        foreach ($input_value as $item_2_id) {
            if (in_array($item_2_id, $item_2_ids_db)) {
                // Value exist
                continue;
            }

            $success = $commondb_relation->add(array_merge($extra_input, [
                $item_1_fk => $item_1_id,
                $item_2_fk => $item_2_id,
            ]));
            if (!$success) {
                $warning = "Failed to add " . get_class($commondb_relation);
                trigger_error($warning, E_USER_WARNING);
            }
        }

        unset($this->input[$field]);
    }

    /**
     * Automatically load 1-N links values for the current item.
     *
     * @param string $commondb_relation Valid class extending CommonDBRelation
     * @param string $field             Target field in the item input
     * @param array  $extra_input       Fixed value to be used when searching
     *                                  for existing values
     *
     * @return void
     */
    protected function load1NTableData(
        string $commondb_relation,
        string $field,
        array $extra_input = []
    ): void {
        // Check $commondb_connexity parameter
        if (!is_a($commondb_relation, CommonDBRelation::class, true)) {
            $error = "$commondb_relation is not a CommonDBRelation item";
            throw new InvalidArgumentException($error);
        }

        $commondb_relation = new $commondb_relation();

        // Compute which item is item_1 and item_2
        $relation_position = $commondb_relation::getMemberPosition(static::class);
        if ($relation_position === 1) {
            $item_1_fk = $commondb_relation::$items_id_1;
            $item_1_id = $this->getID();
            $item_2_fk = $commondb_relation::$items_id_2;
        } elseif ($relation_position === 2) {
            $item_1_fk = $commondb_relation::$items_id_2;
            $item_1_id = $this->getID();
            $item_2_fk = $commondb_relation::$items_id_1;
        } else {
            $error = static::class . " is not part of the " . get_class($commondb_relation) . " relation";
            throw new InvalidArgumentException($error);
        }

        // Load existing value
        $existing_relations = $commondb_relation->find(
            array_merge($extra_input, [
                $item_1_fk => $item_1_id,
            ])
        );

        $this->fields[$field] = array_column($existing_relations, $item_2_fk);
    }

    /**
     * Get the browser tab name for a new item: "{itemtype} - New item"
     * To be overriden by child classes if they want to display something else
     *
     * @return string
     */
    public static function getBrowserTabNameForNewItem(): string
    {
        return sprintf(
            __('%1$s - %2$s'),
            static::getTypeName(1),
            __("New item")
        );
    }

    /**
     * Get the browser tab name for an item: "{itemtype} - {header name}"
     * {Header name} is usually the item name (see $this->getName())
     * To be overriden by child classes if they want to display something else
     *
     * @return string
     */
    public function getBrowserTabName(): string
    {
        return sprintf(
            __('%1$s - %2$s'),
            static::getTypeName(1),
            $this->getHeaderName()
        );
    }

    /**
     * Display a full helpdesk page (header + content + footer) for a given item
     *
     * Right checks and reauth process are processed in this method.
     *
     * @param int|string  $id      Id of the item to be displayed, may be a
     *                             string due to some weird default values.
     *                             Will be cast to int straight away.
     * @param null|array  $menus   Menu path used to load specific JS file and
     *                             show breadcrumbs, see $CFG_GLPI['javascript']
     *                             and Html::includeHeader()
     *                             Three possible formats:
     *                             - [menu 1, menu 2, menu 3]
     *                             - [
     *                                'central'  => [menu 1, menu 2, menu 3],
     *                                'helpdesk' => [menu 1, menu 2, menu 3],
     *                               ]
     *                             - null (use auto computed values, mainly
     *                             used for children of CommonDropdown that can
     *                             define their menus as object properties)
     * @param array<string,mixed> $options  Display options
     *
     * @return void
     */
    public static function displayFullPageForItem(
        $id,
        ?array $menus = null,
        array $options = []
    ): void {
        Profiler::getInstance()->start(static::class . '::displayFullPageForItem');
        $id = (int) $id;
        $item = new static();

        $menus = is_array($menus) ? $menus : [];

        // Check current interface
        $interface = Session::getCurrentInterface();
        if ($interface !== false && isset($menus[$interface])) {
            // Load specific menus for this interface
            $menus = $menus[$interface];
        }

        // New item, check create rights
        if (static::isNewID($id)) {
            $item->checkGlobal(CREATE);

            // Tab name will be generic (item isn't saved yet)
            $title = static::getBrowserTabNameForNewItem();
        } else {
            // Existing item : check() loads it and checks read rights.
            // It throws NotFound/AccessDenied or redirects to the re-authentication prompt when needed.
            $item->check($id, READ);

            // Tab name will be specific to the loaded item
            $title = $item->getBrowserTabName();
        }

        // Show header
        if ($interface == 'central') {
            Profiler::getInstance()->start(static::class . '::displayCentralHeader');
            static::displayCentralHeader($title, $menus);
            Profiler::getInstance()->stop(static::class . '::displayCentralHeader');
        } else {
            static::displayHelpdeskHeader($title, $menus);
        }

        if (!isset($options['id'])) {
            $options['id'] = $id;
        }
        // Show item
        $options['loaded'] = true;
        Profiler::getInstance()->start(static::class . '::display');
        $item->display($options);
        Profiler::getInstance()->stop(static::class . '::display');

        // Show footer
        if ($interface == 'central') {
            // No need to stop profiler here. The footer ends every section still running.
            Html::footer();
        } else {
            Html::helpFooter();
        }
    }

    /**
     * Display a header for the "central" interface
     *
     * @param null|string $title
     * @param array|null  $menus
     *
     * @return void
     */
    public static function displayCentralHeader(
        ?string $title = null,
        ?array $menus = null
    ): void {
        // Default title if not specified: current itemtype
        if (is_null($title)) {
            $title = static::getTypeName(1);
        }

        Profiler::getInstance()->start('Html::header');
        Html::header(
            $title,
            '',
            $menus[0] ?? 'none',
            $menus[1] ?? 'none',
            $menus[2] ?? '',
            false
        );
        Profiler::getInstance()->stop('Html::header');
    }

    /**
     * Display a header for the "helpdesk" interface
     *
     * @param null|string $title
     * @param array|null  $menus
     *
     * @return void
     */
    public static function displayHelpdeskHeader(
        ?string $title = null,
        ?array $menus = null
    ): void {
        // Default title if not specified: itemtype
        if (is_null($title)) {
            $title = static::getTypeName(1);
        }

        Html::helpHeader(
            $title,
            $menus[0] ?? 'self-service',
            $menus[1] ?? 'none',
            $menus[2] ?? '',
            false
        );
    }

    /**
     * Delete alerts of given types related to current item.
     *
     * @param array $types
     *
     * @return void
     *
     * @since 10.0.0
     */
    final public function cleanAlerts(array $types): void
    {
        if (in_array('date_expiration', $this->updates)) {
            $input = [
                'type'     => $types,
                'itemtype' => static::class,
                'items_id' => $this->fields['id'],
            ];
            $alert = new Alert();
            $alert->deleteByCriteria($input, true);
        }
    }

    public function isGlobal(): bool
    {
        if (!$this->isField('is_global')) {
            return false;
        }

        $confname = strtolower(static::class) . 's_management_restrict';
        if (Config::getConfigurationValue('core', $confname) == Config::GLOBAL_MANAGEMENT) {
            $is_global = true;
        } elseif (Config::getConfigurationValue('core', $confname) == Config::UNIT_MANAGEMENT) {
            $is_global = false;
        } else {
            $is_global = ($this->fields['is_global'] ?? false) == 1;
        }

        return $is_global;
    }

    /**
     * Return reference event name for given event.
     *
     * @param string $event
     *
     * @since 10.0.7
     */
    public static function getMessageReferenceEvent(string $event): ?string
    {
        switch ($event) {
            case 'new':
            case 'update':
            case 'delete':
            case 'user_mention':
                // Add the CRUD actions and the `user_mention` notifications to thread instantiated by `new` event
                $reference_event = 'new';
                break;
            default:
                // Other actions should have their own thread
                $reference_event = null;
                break;
        }
        return $reference_event;
    }

    /**
     * Return system SQL criteria to apply when fetching table values of current itemtype.
     * These criteria will be applied when fetching a list of items identified by their itemtype/table,
     * for instance, when fetching available dropdown values, or a list of linked items.
     * These criteria will be added in the `WHERE` conditions.
     *
     * @param string|null $tablename    Table name to use for field in SQL query, can be used to prevent ambiguous field naming.
     *
     * @return array
     */
    public static function getSystemSQLCriteria(?string $tablename = null): array
    {
        return [];
    }

    public static function clearSearchOptionCache(): void
    {
        self::$search_options_cache = [];
    }

    /**
     * Return the action to execute after a generic form action has been done.
     */
    public static function getPostFormAction(string $form_action, bool $action_success): ?string
    {
        return match ($form_action) {
            'add' => $action_success ? 'backcreated' : 'back',
            'update' => 'back',
            'delete', 'restore', 'purge' => 'list',
            'unglobalize' => 'form',
            default => null,
        };
    }

    public static function getByUuid(string $uuid): ?static
    {
        $store = UuidStore::getInstance();
        $content = $store->get($uuid);
        if ($content instanceof static) {
            return $content;
        }

        $item = new static();
        if ($item->getFromDBByCrit(['uuid' => $uuid])) {
            return $item;
        }

        return null;
    }

    /**
     * @param 'ASC'|'DESC' $order
     */
    public static function displayList(
        array $criteria,
        int $sort_search_option_id,
        string $order = 'ASC'
    ): void {
        Search::showList(static::class, [
            'criteria'           => $criteria,
            'showmassiveactions' => false,
            'hide_controls'      => true,
            'sort'               => $sort_search_option_id,
            'order'              => $order,
            'as_map'             => false,
        ]);
    }

    /** @return iterable<static> */
    public static function getSeveralFromDBByCrit(
        array $where = [],
        array $order = [],
        ?int $limit = null,
    ): iterable {
        $data = (new static())->find(
            $where,
            $order,
            $limit,
        );
        foreach ($data as $row) {
            $item = new static();
            $item->getFromResultSet($row);
            $item->post_getFromDB();
            yield $item;
        }
    }
}
