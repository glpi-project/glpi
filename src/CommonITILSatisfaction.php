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
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryIdentifier;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Toolbox\URL;

use function Safe\preg_replace;
use function Safe\strtotime;

abstract class CommonITILSatisfaction extends CommonDBTM
{
    public bool $dohistory         = true;
    public array $history_blacklist = ['date_answered'];

    /**
     * Survey is done internally
     */
    public const TYPE_INTERNAL = 1;

    /**
     * Survey is done externally
     */
    public const TYPE_EXTERNAL = 2;

    abstract public static function getConfigSufix(): string;
    abstract public static function getSearchOptionIDOffset(): int;

    public static function getTypeName($nb = 0)
    {
        return __('Satisfaction');
    }

    public static function getIcon()
    {
        return 'ti ti-star';
    }

    public static function getItemInstance(): CommonITILObject
    {
        $class = preg_replace('/Satisfaction$/', '', static::class);

        if (!is_a($class, CommonITILObject::class, true)) {
            throw new LogicException();
        }

        return new $class();
    }

    /**
     * for use showFormHeader
     **/
    public static function getIndexName()
    {
        return static::getItemInstance()::getForeignKeyField();
    }

    public function getLogTypeID()
    {
        $item = static::getItemInstance();
        return [$item::class, $this->fields[$item::getForeignKeyField()]];
    }

    #[Override]
    public static function canView(): bool
    {
        $item = static::getItemInstance();
        return $item::canView();
    }

    #[Override]
    public function canViewItem(): bool
    {
        $item = static::getItemInstance();
        $fk = $item::getForeignKeyField();
        if (!isset($this->fields[$fk])) {
            return false;
        }
        if (!$item->getFromDB($this->fields[$fk])) {
            return false;
        }
        return $item->can($this->fields[$fk], READ);
    }

    /**
     * Build the SQL criteria restricting the parent ITIL objects to those visible by the current user.
     * The returned criteria target the parent item table (without alias).
     *
     * @return array
     */
    public static function getParentVisibilityCriteria(): array
    {
        $user_id = Session::getLoginUserID();
        if ($user_id === false) {
            return [new QueryExpression('false')];
        }
        $user_id = (int) $user_id;

        $item = static::getItemInstance();
        $table = $item::getTable();

        if ($item instanceof Ticket) {
            $entity_criteria = getEntitiesRestrictCriteria($table, 'entities_id', '', false);
            if (Session::haveRight(Ticket::$rightname, Ticket::READALL)) {
                return $entity_criteria;
            }

            $or = [];
            if (Session::haveRight(Ticket::$rightname, Ticket::READMY)) {
                $or[] = [
                    $table . '.users_id_recipient' => $user_id,
                ];
                $or[] = [
                    $table . '.id' => new QuerySubQuery([
                        'SELECT' => Ticket_User::getTableField('tickets_id'),
                        'FROM' => Ticket_User::getTable(),
                        'WHERE' => [
                            'users_id' => $user_id,
                            'type' => [CommonITILActor::REQUESTER, CommonITILActor::OBSERVER],
                        ],
                    ]),
                ];
            }

            $groups = $_SESSION['glpigroups'] ?? [];
            if (Session::haveRight(Ticket::$rightname, Ticket::READGROUP) && !empty($groups)) {
                $or[] = [
                    $table . '.id' => new QuerySubQuery([
                        'SELECT' => Group_Ticket::getTableField('tickets_id'),
                        'FROM' => Group_Ticket::getTable(),
                        'WHERE' => [
                            'groups_id' => $groups,
                            'type' => [CommonITILActor::REQUESTER, CommonITILActor::OBSERVER],
                        ],
                    ]),
                ];
            }

            if (Session::haveRight(Ticket::$rightname, Ticket::READNEWTICKET)) {
                $or[] = [
                    $table . '.status' => CommonITILObject::INCOMING,
                ];
            }

            if (Session::haveRight(Ticket::$rightname, Ticket::READASSIGN)) {
                $or[] = [
                    $table . '.id' => new QuerySubQuery([
                        'SELECT' => Ticket_User::getTableField('tickets_id'),
                        'FROM' => Ticket_User::getTable(),
                        'WHERE' => [
                            'users_id' => $user_id,
                            'type' => CommonITILActor::ASSIGN,
                        ],
                    ]),
                ];
                if (!empty($groups)) {
                    $or[] = [
                        $table . '.id' => new QuerySubQuery([
                            'SELECT' => Group_Ticket::getTableField('tickets_id'),
                            'FROM' => Group_Ticket::getTable(),
                            'WHERE' => [
                                'groups_id' => $groups,
                                'type' => CommonITILActor::ASSIGN,
                            ],
                        ]),
                    ];
                }
            }

            if (Session::haveRightsOr(TicketValidation::$rightname, TicketValidation::getValidateRights())) {
                $or[] = [
                    $table . '.id' => new QuerySubQuery([
                        'SELECT' => TicketValidation::getTableField('tickets_id'),
                        'FROM' => TicketValidation::getTable(),
                        'WHERE' => TicketValidation::getTargetCriteriaForUser($user_id),
                    ]),
                ];
            }

            if (empty($or)) {
                return [new QueryExpression('false')];
            }

            return [
                'AND' => [
                    $entity_criteria,
                    ['OR' => $or],
                ],
            ];
        }

        if ($item instanceof Change) {
            $entity_criteria = getEntitiesRestrictCriteria($table, 'entities_id', '', true);
            if (Session::haveRight(Change::$rightname, Change::READALL)) {
                return $entity_criteria;
            }

            $or = [];
            if (Session::haveRight(Change::$rightname, Change::READMY)) {
                $or[] = [
                    $table . '.id' => new QuerySubQuery([
                        'SELECT' => Change_User::getTableField('changes_id'),
                        'FROM' => Change_User::getTable(),
                        'WHERE' => [
                            'users_id' => $user_id,
                            'type' => [CommonITILActor::REQUESTER, CommonITILActor::OBSERVER, CommonITILActor::ASSIGN],
                        ],
                    ]),
                ];
                $groups = $_SESSION['glpigroups'] ?? [];
                if (!empty($groups)) {
                    $or[] = [
                        $table . '.id' => new QuerySubQuery([
                            'SELECT' => Change_Group::getTableField('changes_id'),
                            'FROM' => Change_Group::getTable(),
                            'WHERE' => [
                                'groups_id' => $groups,
                                'type' => [CommonITILActor::REQUESTER, CommonITILActor::OBSERVER, CommonITILActor::ASSIGN],
                            ],
                        ]),
                    ];
                }
            }

            if (Session::haveRightsOr(ChangeValidation::$rightname, ChangeValidation::getValidateRights())) {
                $or[] = [
                    $table . '.id' => new QuerySubQuery([
                        'SELECT' => ChangeValidation::getTableField('changes_id'),
                        'FROM' => ChangeValidation::getTable(),
                        'WHERE' => ChangeValidation::getTargetCriteriaForUser($user_id),
                    ]),
                ];
            }

            if (empty($or)) {
                return [new QueryExpression('false')];
            }

            return [
                'AND' => [
                    $entity_criteria,
                    ['OR' => $or],
                ],
            ];
        }

        return [new QueryExpression('false')];
    }

    public static function canUpdate(): bool
    {
        $item = static::getItemInstance();
        return (Session::haveRight($item::$rightname, READ));
    }

    #[Override]
    public function canUpdateItem(): bool
    {
        $item = static::getItemInstance();
        if (!$item->getFromDB($this->fields[$item::getForeignKeyField()])) {
            return false;
        }

        // you can't change if your answer > 12h
        if (
            !is_null($this->fields['date_answered'])
            && ((time() - strtotime($this->fields['date_answered'])) > (12 * HOUR_TIMESTAMP))
        ) {
            return false;
        }

        if (
            $item->isUser(CommonITILActor::REQUESTER, Session::getLoginUserID())
            || ($item->fields["users_id_recipient"] === Session::getLoginUserID() && Session::haveRight($item::$rightname, $item::SURVEY))
            || (isset($_SESSION["glpigroups"])
                && $item->haveAGroup(CommonITILActor::REQUESTER, $_SESSION["glpigroups"]))
        ) {
            return true;
        }
        return false;
    }

    /**
     *
     * @param CommonITILObject $item The item this satisfaction is for
     *
     * @return void
     *
     * @deprecated 12.0.0
     */
    public function showSatisactionForm($item)
    {
        Toolbox::deprecated();
        $this->showSatisfactionForm($item);
    }

    /**
     * form for satisfaction
     *
     * @param CommonITILObject $item The item this satisfaction is for
     * @param bool $add_form_header
     *
     * @return void
     **/
    public function showSatisfactionForm($item, bool $add_form_header = true)
    {
        $options             = [];
        $options['colspan']  = 1;
        $options['candel'] = false;

        // for external inquest => link
        if ((int) $this->fields["type"] === self::TYPE_EXTERNAL) {
            $url = Entity::generateLinkSatisfaction($item);
            TemplateRenderer::getInstance()->display('/components/itilobject/itilsatisfaction.html.twig', [
                'url' => URL::sanitizeURL($url),
            ]);
        } else { // for internal inquest => form
            $config_suffix = $item instanceof Ticket ? '' : ('_' . strtolower($item::class));

            if ($add_form_header) {
                $this->showFormHeader($options);
            }
            // Set default satisfaction to 3 if not set
            if (is_null($this->fields["satisfaction"])) {
                $default_rate = Entity::getUsedConfig('inquest_config' . $config_suffix, $item->fields['entities_id'], 'inquest_default_rate' . $config_suffix);
                $this->fields["satisfaction"] = $default_rate;
            }
            $max_rate = Entity::getUsedConfig('inquest_config' . $config_suffix, $item->fields['entities_id'], 'inquest_max_rate' . $config_suffix);
            $duration = (int) Entity::getUsedConfig('inquest_config' . $config_suffix, $item->fields['entities_id'], 'inquest_duration' . $config_suffix);
            $expired = $duration !== 0 && (time() - strtotime($this->fields['date_begin'])) > $duration * DAY_TIMESTAMP;
            TemplateRenderer::getInstance()->display('/components/itilobject/itilsatisfaction.html.twig', [
                'item'   => $this,
                'parent_item' => $item,
                'max_rate' => $max_rate,
                'params' => $options,
                'expired' => $expired,
            ]);
        }
    }

    public function prepareInputForUpdate($input)
    {
        if (array_key_exists('satisfaction', $input) && $input['satisfaction'] >= 0) {
            $input["date_answered"] = $_SESSION["glpi_currenttime"];
        }

        if (array_key_exists('satisfaction', $input) || array_key_exists('comment', $input)) {
            $satisfaction = array_key_exists('satisfaction', $input) ? $input['satisfaction'] : $this->fields['satisfaction'];
            $comment      = array_key_exists('comment', $input) ? $input['comment'] : $this->fields['comment'];
            $itemtype     = static::getItemInstance()::class;
            $entities_id  = $this->getItemEntity($itemtype, $this->fields[$itemtype::getForeignKeyField()]);

            $config_suffix = $itemtype === Ticket::class ? '' : ('_' . strtolower($itemtype));
            $inquest_mandatory_comment = Entity::getUsedConfig('inquest_config' . $config_suffix, $entities_id, 'inquest_mandatory_comment' . $config_suffix);
            if ($inquest_mandatory_comment && ($satisfaction <= $inquest_mandatory_comment) && empty($comment)) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(__('Comment is required if score is less than or equal to %d'), $inquest_mandatory_comment)),
                    false,
                    ERROR
                );
                return false;
            }
        }

        if (array_key_exists('satisfaction', $input) && $input['satisfaction'] >= 0) {
            $item = static::getItemInstance();
            $fkey = static::getIndexName();
            if ($item->getFromDB($input[$fkey] ?? $this->fields[$fkey])) {
                $max_rate = Entity::getUsedConfig(
                    'inquest_config',
                    $item->fields['entities_id'],
                    'inquest_max_rate' . static::getConfigSufix()
                );
                $input['satisfaction_scaled_to_5'] = $input['satisfaction'] / ($max_rate / 5);
            }
        }

        return $input;
    }

    public function post_addItem()
    {
        global $CFG_GLPI;

        if (!isset($this->input['_disablenotif']) && $CFG_GLPI["use_notifications"]) {
            $item = static::getItemInstance();
            if ($item->getFromDB($this->fields[$item::getForeignKeyField()])) {
                NotificationEvent::raiseEvent("satisfaction", $item, [], $this);
            }
        }
    }

    /**
     * @param bool $history
     *
     * @return void
     */
    public function post_UpdateItem($history = true)
    {
        global $CFG_GLPI;

        if (!isset($this->input['_disablenotif']) && $CFG_GLPI["use_notifications"]) {
            // Send notification only if fields related to reply are updated.
            $answer_updates = array_filter(
                $this->updates,
                fn($field) => in_array($field, ['satisfaction', 'comment'])
            );

            $item = static::getItemInstance();
            if (count($answer_updates) > 1 && $item->getFromDB($this->fields[$item::getForeignKeyField()])) {
                NotificationEvent::raiseEvent("replysatisfaction", $item, [], $this);
            }
        }
    }

    /**
     * display satisfaction value
     *
     * @param int|float $value Between 0 and 10
     * @param int $entities_id
     *
     * @return string
     */
    public static function displaySatisfaction($value, $entities_id)
    {
        if (!is_numeric($value)) {
            return "";
        }

        $max_rate = (int) Entity::getUsedConfig(
            'inquest_config',
            $entities_id,
            'inquest_max_rate' . static::getConfigSufix()
        );

        return TemplateRenderer::getInstance()->render('components/form/rating.html.twig', [
            'value' => max(0, min($value, $max_rate)),
            'max' => $max_rate,
            'readonly' => true,
        ]);
    }


    /**
     * Get name of inquest type
     *
     * @param int $value Survey type ID
     *
     * @return string
     */
    public static function getTypeInquestName($value)
    {

        switch ($value) {
            case self::TYPE_INTERNAL:
                return __('Internal survey');

            case self::TYPE_EXTERNAL:
                return __('External survey');

            default:
                // Get value if not defined
                return (string) $value;
        }
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {

        if (!is_array($values)) {
            $values = [$field => $values];
        }
        switch ($field) {
            case 'type':
                return htmlescape(self::getTypeInquestName($values[$field]));
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {

        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $options['display'] = false;

        switch ($field) {
            case 'type':
                $options['value'] = $values[$field];
                $typeinquest = [
                    self::TYPE_INTERNAL => __('Internal survey'),
                    self::TYPE_EXTERNAL => __('External survey'),
                ];
                return Dropdown::showFromArray($name, $typeinquest, $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    public static function getFormURLWithID($id = 0, $full = true)
    {

        $satisfaction = new static();
        if (!$satisfaction->getFromDB($id)) {
            return '';
        }

        $item = static::getItemInstance();
        return $item::getFormURLWithID($satisfaction->fields[$item::getForeignKeyField()]) . '&forcetab=' . $item::class . '$3';
    }

    /**
     * @return array
     */
    public static function rawSearchOptionsToAdd()
    {
        global $DB;

        $base_id = static::getSearchOptionIDOffset();
        $table = static::getTable();
        $parent_table = static::getItemInstance()::getTable();

        $tab[] = [
            'id'                 => 'satisfaction',
            'name'               => __('Satisfaction survey'),
        ];

        $tab[] = [
            'id'                 => 31 + $base_id,
            'table'              => $table,
            'field'              => 'type',
            'name'               => _n('Type', 'Types', 1),
            'massiveaction'      => false,
            'searchtype'         => ['equals', 'notequals'],
            'searchequalsonfield' => true,
            'joinparams'         => [
                'jointype'           => 'child',
            ],
            'datatype'           => 'specific',
        ];

        $tab[] = [
            'id'                 => 60 + $base_id,
            'table'              => $table,
            'field'              => 'date_begin',
            'name'               => __('Creation date'),
            'datatype'           => 'datetime',
            'massiveaction'      => false,
            'joinparams'         => [
                'jointype'           => 'child',
            ],
        ];

        $tab[] = [
            'id'                 => 61 + $base_id,
            'table'              => $table,
            'field'              => 'date_answered',
            'name'               => __('Response date'),
            'datatype'           => 'datetime',
            'massiveaction'      => false,
            'joinparams'         => [
                'jointype'           => 'child',
            ],
        ];

        $tab[] = [
            'id'                 => 62 + $base_id,
            'table'              => $table,
            'field'              => 'satisfaction',
            'name'               => __('Satisfaction'),
            'datatype'           => 'number',
            'massiveaction'      => false,
            'joinparams'         => [
                'jointype'           => 'child',
            ],
            'additionalfields' => ['TABLE.entities_id'],
        ];

        $tab[] = [
            'id'                 => 63 + $base_id,
            'table'              => $table,
            'field'              => 'comment',
            'name'               => _n('Comment', 'Comments', Session::getPluralNumber()),
            'datatype'           => 'text',
            'massiveaction'      => false,
            'joinparams'         => [
                'jointype'           => 'child',
            ],
        ];

        $sql = "WITH RECURSIVE entity_tree AS (
                SELECT
                    id,
                    entities_id,
                    inquest_duration
                FROM
                    glpi_entities
                WHERE
                    inquest_config != -2
                UNION ALL
                SELECT
                    e.id,
                    e.entities_id,
                    et.inquest_duration
                FROM
                    glpi_entities e
                INNER JOIN
                    entity_tree et
                    ON e.entities_id = et.id
                WHERE
                    e.inquest_config = -2
            )
            SELECT
                id AS entity_id,
                inquest_duration
            FROM
                entity_tree
        ";

        $subquery = new QueryExpression("($sql) AS durations");

        $tab[] = [
            'id'                 => 75 + $base_id,
            'table'              => $table,
            'field'              => 'inquest_duration',
            'name'               => __('End date'),
            'datatype'           => 'datetime',
            'maybefuture'        => true,
            'massiveaction'      => false,
            'joinparams'         => [
                'jointype'           => 'child',
            ],
            'usehaving'          => true,
            'nometa'             => true,
            'computation'        => QueryFunction::if(
                condition: new QueryExpression("EXISTS (SELECT 1 FROM $subquery WHERE durations.entity_id = $parent_table.entities_id AND durations.inquest_duration > 0)"),
                true_expression: QueryFunction::dateAdd(
                    date: new QueryIdentifier("$table.date_begin"),
                    interval: new QueryExpression("(SELECT durations.inquest_duration FROM $subquery WHERE durations.entity_id = $parent_table.entities_id)"),
                    interval_unit: 'DAY',
                ),
                false_expression: new QueryExpression($DB::quoteValue(''))
            ),
        ];

        return $tab;
    }
}
