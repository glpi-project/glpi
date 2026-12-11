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
use Glpi\ContentTemplates\Parameters\CommonITILObjectParameters;
use Glpi\ContentTemplates\Parameters\TicketParameters;
use Glpi\ContentTemplates\ParametersPreset;
use Glpi\ContentTemplates\TemplateManager;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryIdentifier;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Event;
use Glpi\RichText\RichText;
use Glpi\RichText\UserMention;
use Glpi\Search\DefaultSearchRequestInterface;
use Glpi\Urgency;
use Safe\DateTime;
use Safe\Exceptions\DatetimeException;

use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\preg_replace_callback;
use function Safe\strtotime;

/**
 * Ticket Class
 *
 * Additionnal fields for $input add/update
 *  - _olas_id : array of olas to associate with the ticket, used only if _la_update field is set
 *  - _la_update : flag to know if _olas_id field must be handled. Do not handle unless it's true
 *  - _la_append : flag to know if _olas_id must be appended to the existing olas without removing the existing ones
 *
 *  - _groups_id_assign : assign the ticket to a group
 *  - _users_id_assign : assign the ticket to a user
 *
 * @phpstan-import-type ItemOlaData from Item_Ola
 **/
class Ticket extends CommonITILObject implements DefaultSearchRequestInterface
{
    // From CommonDBTM
    public bool $dohistory                   = true;
    protected static array $forward_entity_to = [TicketValidation::class, TicketCost::class];

    // From CommonITIL
    public string $userlinkclass               = Ticket_User::class;
    public string $grouplinkclass              = Group_Ticket::class;
    public string $supplierlinkclass           = Supplier_Ticket::class;

    public static string $rightname                   = 'ticket';

    protected bool $userentity_oncreate      = true;

    public const MATRIX_FIELD                  = 'priority_matrix';
    public const URGENCY_MASK_FIELD            = 'urgency_mask';
    public const IMPACT_MASK_FIELD             = 'impact_mask';
    public const STATUS_MATRIX_FIELD           = 'ticket_status';

    // Specific ones
    /**
     * Hardware datas used by getFromDBwithData
     */
    public array $hardwaredatas = [];
    /**
     * Is a hardware found in getHardwareData / getFromDBwithData : hardware link to the job
     */
    public int $computerfound = 0;
    /**
     * Whether the current update is performed by an SLA escalation level; set server side only, never from input.
     */
    public bool $is_sla_level_update = false;

    // Request type
    public const INCIDENT_TYPE = 1;
    // Demand type
    public const DEMAND_TYPE   = 2;

    public const READGROUP        =   2048;
    public const READASSIGN       =   4096;
    public const ASSIGN           =   8192;
    public const STEAL            =  16384;
    public const OWN              =  32768;
    public const CHANGEPRIORITY   =  65536;
    public const READNEWTICKET    = 262144;

    #[Override]
    public static function supportHelpdeskDisplayPreferences(): bool
    {
        return true;
    }

    public function getForbiddenStandardMassiveAction()
    {

        $forbidden = parent::getForbiddenStandardMassiveAction();

        if (!Session::haveRightsOr(self::$rightname, [DELETE, PURGE])) {
            $forbidden[] = 'delete';
            $forbidden[] = 'purge';
            $forbidden[] = 'restore';
        }

        return $forbidden;
    }


    public static function getTypeName($nb = 0)
    {
        return _n('Ticket', 'Tickets', $nb);
    }


    public static function getMenuShorcut()
    {
        return 't';
    }


    public static function getAdditionalMenuContent()
    {

        if (static::canCreate()) {
            $menu = [
                'create_ticket' => [
                    'title' => __('Create ticket'),
                    'page'  => static::getFormURL(false),
                    'icon'  => 'ti ti-plus',
                ],
            ];
            return $menu;
        } else {
            return self::getAdditionalMenuOptions();
        }
    }


    public function canAssign()
    {
        if ($this->isDeleted() || (!$this->isNewItem() && $this->isClosed())) {
            return false;
        }
        return Session::haveRight(static::$rightname, self::ASSIGN);
    }


    public function canAssignToMe()
    {

        if (
            $this->isDeletedOrClosed()
        ) {
            return false;
        }
        return (Session::haveRight(self::$rightname, self::STEAL)
              || (Session::haveRight(self::$rightname, self::OWN)
                  && ($this->countUsers(CommonITILActor::ASSIGN) == 0)));
    }


    /**
     * Check whether a specific user has the right to assign themselves to this ticket,
     * based on their own profile rights rather than the current session.
     *
     * @since 11.0.8
     * @param int $user_id
     *
     * @return bool
     */
    public function canAssignToUser(int $user_id): bool
    {
        if (
            $this->isDeletedOrClosed()
        ) {
            return false;
        }

        $entity_id = $this->fields['entities_id'] ?? 0;

        return (
            Profile::haveUserRight($user_id, self::$rightname, self::STEAL, $entity_id)
            || (
                Profile::haveUserRight($user_id, self::$rightname, self::OWN, $entity_id)
                && $this->countUsers(CommonITILActor::ASSIGN) == 0
            )
        );
    }

    private function isDeletedOrClosed(): bool
    {
        return (isset($this->fields['is_deleted']) && $this->fields['is_deleted'] == 1
            || isset($this->fields['status']) && in_array($this->fields['status'], static::getClosedStatusArray()));
    }

    /**
     * @param int $ticket_id
     * @param int $user_id
     *
     * @return void
     */
    public static function assignToMe($ticket_id, $user_id)
    {
        $ticket = new Ticket();
        if ($ticket->getFromDB($ticket_id)) {
            $ticket_user = new Ticket_User();
            $ticket_user = $ticket_user->find([
                'tickets_id' => $ticket_id,
                'users_id'   => $user_id,
            ]);
            if (!count($ticket_user) && $ticket->canAssignToUser($user_id)) {
                $ticket->update([
                    'id' => $ticket_id,
                    '_users_id_assign' => $user_id,
                ]);
            }
        }
    }


    public static function canUpdate(): bool
    {

        // To allow update of urgency and category for post-only
        if (Session::getCurrentInterface() == "helpdesk") {
            return Session::haveRight(self::$rightname, CREATE);
        }

        return Session::haveRightsOr(
            self::$rightname,
            [UPDATE,
                self::ASSIGN,
                self::STEAL,
                self::OWN,
                self::CHANGEPRIORITY,
            ]
        );
    }


    public static function canView(): bool
    {
        return (Session::haveRightsOr(
            self::$rightname,
            [self::READALL, self::READMY, UPDATE, self::READASSIGN,
                self::READGROUP,
                self::OWN,
                self::READNEWTICKET,
            ]
        )
              || Session::haveRightsOr(TicketValidation::$rightname, TicketValidation::getValidateRights()));
    }


    /**
     * Is the current user have right to show the current ticket ?
     *
     * @return bool
     **/
    public function canViewItem(): bool
    {
        if (!Session::haveAccessToEntity($this->getEntityID())) {
            return false;
        }

        // Can see all tickets
        if (Session::haveRight(self::$rightname, self::READALL)) {
            return true;
        }

        // Can see my tickets
        if (
            Session::haveRight(self::$rightname, self::READMY)
            && (
                $this->fields["users_id_recipient"] === Session::getLoginUserID()
                || $this->isUser(CommonITILActor::REQUESTER, Session::getLoginUserID())
                || $this->isUser(CommonITILActor::OBSERVER, Session::getLoginUserID())
            )
        ) {
            return true;
        }

        // Can see my groups tickets
        if (
            Session::haveRight(self::$rightname, self::READGROUP)
            && isset($_SESSION["glpigroups"])
            && (
                $this->haveAGroup(CommonITILActor::REQUESTER, $_SESSION["glpigroups"])
                || $this->haveAGroup(CommonITILActor::OBSERVER, $_SESSION["glpigroups"])
            )
        ) {
            return true;
        }

        // Can see tickets considered as new (incoming status)
        if (
            Session::haveRight(self::$rightname, self::READNEWTICKET)
            && $this->fields["status"] == self::INCOMING
        ) {
            return true;
        }

        // Can see assigned tickets
        if (
            Session::haveRight(self::$rightname, self::READASSIGN)
            && (
                $this->isUser(CommonITILActor::ASSIGN, Session::getLoginUserID())
                || (
                    isset($_SESSION["glpigroups"])
                    && $this->haveAGroup(CommonITILActor::ASSIGN, $_SESSION["glpigroups"])
                )
            )
        ) {
            return true;
        }

        // Can validate tickets
        if (
            Session::haveRightsOr(TicketValidation::$rightname, TicketValidation::getValidateRights())
            && TicketValidation::canValidate($this->fields["id"])
        ) {
            return true;
        }

        return false;
    }


    /**
     * Is the current user have right to approve solution of the current ticket ?
     *
     * @return bool
     **/
    public function canApprove()
    {

        return ((($this->fields["users_id_recipient"] === Session::getLoginUserID())
               &&  Session::haveRight(Ticket::$rightname, Ticket::SURVEY))
              || $this->isUser(CommonITILActor::REQUESTER, Session::getLoginUserID())
              || (isset($_SESSION["glpigroups"])
                  && $this->haveAGroup(CommonITILActor::REQUESTER, $_SESSION["glpigroups"])));
    }

    protected function canRecipientApprove(int $users_id): bool
    {
        if ($users_id === (int) Session::getLoginUserID()) {
            // Active profile only, as in canApprove()
            return Session::haveRight(self::$rightname, self::SURVEY);
        }
        return Profile::haveUserRight($users_id, self::$rightname, self::SURVEY, $this->getEntityID());
    }


    public function canMassiveAction($action, $field, $value)
    {

        switch ($action) {
            case 'update':
                switch ($field) {
                    case 'itilcategories_id':
                        $cat = new ITILCategory();
                        if ($cat->getFromDB($value)) {
                            switch ($this->fields['type']) {
                                case self::INCIDENT_TYPE:
                                    if (!$cat->fields['is_incident']) {
                                        return false;
                                    }
                                    break;
                                case self::DEMAND_TYPE:
                                    if (!$cat->fields['is_request']) {
                                        return false;
                                    }
                                    break;
                                default:
                                    break;
                            }
                        }
                        break;
                }
                break;
        }
        return parent::canMassiveAction($action, $field, $value);
    }

    /**
     * Check if current user can take into account the ticket.
     *
     * @return bool
     */
    public function canTakeIntoAccount()
    {

        // Can take into account if user is assigned user
        if (
            $this->isUser(CommonITILActor::ASSIGN, Session::getLoginUserID())
            || (isset($_SESSION["glpigroups"])
             && $this->haveAGroup(CommonITILActor::ASSIGN, $_SESSION['glpigroups']))
        ) {
            return true;
        }

        // Cannot take into account if user is a requester (and not assigned)
        if (
            $this->isUser(CommonITILActor::REQUESTER, Session::getLoginUserID())
            || (isset($_SESSION["glpigroups"])
             && $this->haveAGroup(CommonITILActor::REQUESTER, $_SESSION['glpigroups']))
        ) {
            return false;
        }

        $canAddTask = Session::haveRight(TicketTask::$rightname, CommonITILTask::ADDALLITEM);
        $canAddFollowup = Session::haveRightsOr(
            ITILFollowup::$rightname,
            [
                ITILFollowup::ADDALLITEM,
                ITILFollowup::ADDMY,
                ITILFollowup::ADD_AS_GROUP,
            ]
        );

        // Can take into account if user has rights to add tasks or followups,
        // assuming that users that does not have those rights cannot treat the ticket.
        return $canAddTask || $canAddFollowup;
    }

    /**
     * Check if ticket has already been taken into account.
     *
     * @return bool
     */
    public function isAlreadyTakenIntoAccount()
    {

        return array_key_exists('takeintoaccount_delay_stat', $this->fields)
          && $this->fields['takeintoaccount_delay_stat'] != 0;
    }

    /**
     * Get Datas to be added for SLA add
     *
     * @param int                 $slas_id      SLA id
     * @param int                 $entities_id  entity ID of the ticket
     * @param string              $date         begin date of the ticket
     * @param SLM::TTO|SLM::TTR   $type         type of SLA
     *
     * @since 9.1 (before getDatasToAddSla without type parameter)
     *
     * @return array of datas to add in ticket
     **/
    public function getDatasToAddSLA($slas_id, $entities_id, $date, $type)
    {

        [$dateField, $slaField] = SLA::getFieldNames($type);

        $data         = [];

        $sla = new SLA();
        if ($sla->getFromDB($slas_id)) {
            $calendars_id = Entity::getUsedConfig(
                'calendars_strategy',
                $entities_id,
                'calendars_id',
                0
            );
            $sla->setTicketCalendar($calendars_id);
            if ($sla->fields['type'] == SLM::TTR) {
                $data["slalevels_id_ttr"] = SlaLevel::getFirstSlaLevel($slas_id);
            }
            // Compute time_to_resolve
            $data['sla_waiting_duration'] = (int) ($this->fields['sla_waiting_duration'] ?? 0);
            $data[$dateField]             = $sla->computeDate($date, $data['sla_waiting_duration']);
        } else {
            $data["slalevels_id_ttr"]     = 0;
            $data[$slaField]              = 0;
            $data['sla_waiting_duration'] = 0;
        }

        return $data;
    }

    /**
     * Delete Level Agreement for the ticket
     *
     * - update relataed fields in ticket ($laType = SLA only)
     *  - remove Item_Olas
     *  - OlaLevel_Ticket
     *
     * @param class-string<LevelAgreement> $laType
     * @param int $la_id the sla/ola id
     * @param SLM::TTR|SLM::TTO $subtype (SLM::TTR | SLM::TTO) TODO: use a real type (enum)
     * @param bool    $delete_date (default false)
     *
     * @return bool
     * @since 9.2
     */
    public function deleteLevelAgreement($laType, $la_id, $subtype, $delete_date = false)
    {
        if ($laType === 'OLA') {
            // delete Item_Ola, there is just one item_ola for one ticket + ola
            $item_ola = new Item_Ola();
            if (!$item_ola->deleteByCriteria(['olas_id' => (int) $la_id])) {
                throw new RuntimeException('Unable to delete Item_Ola #' . $la_id);
            }

            // delete level agreement level to do
            $level_ticket  = new OlaLevel_Ticket();
            $level_ticket->deleteForTicket($la_id, $subtype);

            return true;
        } elseif ($laType === 'SLA') {
            switch ($subtype) {
                case SLM::TTR:
                    $input['slas_id_ttr'] = 0;
                    if ($delete_date) {
                        $input['time_to_resolve'] = '';
                    }
                    break;

                case SLM::TTO:
                    $input['slas_id_tto'] = 0;
                    if ($delete_date) {
                        $input['time_to_own'] = '';
                    }
                    break;
                default:
                    return false;
            }

            $input['sla_waiting_duration'] = 0;
            $input['id'] = $la_id;

            $level_ticket  = new SlaLevel_Ticket();

            $level_ticket->deleteForTicket($la_id, $subtype);

            return $this->update($input);
        } else {
            throw new Exception('invalid level type');
        }

    }


    /**
     * Is the current user have right to create the current ticket ?
     *
     * @return bool
     **/
    public function canCreateItem(): bool
    {

        if (!Session::haveAccessToEntity($this->getEntityID())) {
            return false;
        }
        return self::canCreate();
    }


    /**
     * Is the current user have right to update the current ticket ?
     *
     * @return bool
     **/
    public function canUpdateItem(): bool
    {
        if (!$this->checkEntity()) {
            return false;
        }

        // for all, if no modification in ticket return true
        if ($this->canRequesterUpdateItem()) {
            return true;
        }

        // for self-service only, if modification in ticket, we can't update the ticket
        if (Session::getCurrentInterface() == "helpdesk") {
            return false;
        }

        // if we don't have global UPDATE right, maybe we can own the current ticket
        if (
            !Session::haveRight(self::$rightname, UPDATE)
            && !$this->ownItem()
        ) {
            //we always return false, as ownItem() = true is managed by below self::canUpdate
            return false;
        }

        return self::canupdate();
    }

    #[Override]
    public function canRequesterUpdateItem()
    {
        return ($this->isUser(CommonITILActor::REQUESTER, Session::getLoginUserID())
               || $this->fields["users_id_recipient"] === Session::getLoginUserID())
              && $this->fields['status'] != self::SOLVED
              && $this->fields['status'] != self::CLOSED
              && $this->numberOfFollowups() == 0
              && $this->numberOfTasks() == 0;
    }

    /**
     * Is the current user have OWN right and is the assigned to the ticket
     *
     * @return bool
     */
    public function ownItem()
    {
        return Session::haveRight(self::$rightname, self::OWN)
             && $this->isUser(CommonITILActor::ASSIGN, Session::getLoginUserID());
    }

    public static function canDelete(): bool
    {

        // to allow delete for self-service only if no action on the ticket
        if (Session::getCurrentInterface() == "helpdesk") {
            return Session::haveRight(self::$rightname, CREATE);
        }
        return Session::haveRight(self::$rightname, DELETE);
    }

    /**
     * is the current user could reopen the current ticket
     * @since  9.2
     * @return bool
     */
    public function canReopen()
    {
        return Session::haveRight(ITILFollowup::$rightname, CREATE)
             && in_array($this->fields["status"], static::getClosedStatusArray())
             && ($this->isAllowedStatus($this->fields['status'], self::INCOMING)
                 || $this->isAllowedStatus($this->fields['status'], self::ASSIGNED));
    }


    /**
     * Is the current user have right to delete the current ticket ?
     *
     * @return bool
     **/
    public function canDeleteItem(): bool
    {

        if (!Session::haveAccessToEntity($this->getEntityID())) {
            return false;
        }

        // user can delete his ticket if no action on it
        if (
            Session::getCurrentInterface() == "helpdesk"
            && (!($this->isUser(CommonITILActor::REQUESTER, Session::getLoginUserID())
               || $this->fields["users_id_recipient"] === Session::getLoginUserID())
             || $this->numberOfFollowups() > 0
             || $this->numberOfTasks() > 0
             || $this->fields["date"] != $this->fields["date_mod"])
        ) {
            return false;
        }

        return static::canDelete();
    }


    /**
     * @see CommonITILObject::getDefaultActorRightSearch()
     **/
    public function getDefaultActorRightSearch($type)
    {

        $right = "all";
        if ($type == CommonITILActor::ASSIGN) {
            $right = "own_ticket";
            if (!Session::haveRight(self::$rightname, self::ASSIGN)) {
                $right = 'id';
            }
        }
        return $right;
    }


    public function pre_deleteItem()
    {
        global $CFG_GLPI;

        if (!isset($this->input['_disablenotif']) && $CFG_GLPI['use_notifications']) {
            NotificationEvent::raiseEvent('delete', $this);
        }
        return true;
    }


    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        /** @var CommonDBTM $item */
        if (static::canView()) {
            $nb    = 0;
            $title = self::getTypeName(Session::getPluralNumber());
            if ($_SESSION['glpishow_count_on_tabs']) {
                switch (get_class($item)) {
                    case User::class:
                        $nb = countElementsInTable(
                            ['glpi_tickets', 'glpi_tickets_users'],
                            [
                                'glpi_tickets_users.tickets_id'  => new QueryIdentifier('glpi_tickets.id'),
                                'glpi_tickets_users.users_id'    => $item->getID(),
                                'glpi_tickets_users.type'        => CommonITILActor::REQUESTER,
                                'glpi_tickets.is_deleted'        => 0,
                            ] + getEntitiesRestrictCriteria(self::getTable())
                        );
                        $title = __('Created tickets');
                        break;

                    case Supplier::class:
                        $nb = countElementsInTable(
                            ['glpi_tickets', 'glpi_suppliers_tickets'],
                            [
                                'glpi_suppliers_tickets.tickets_id'    => new QueryIdentifier('glpi_tickets.id'),
                                'glpi_suppliers_tickets.suppliers_id'  => $item->getID(),
                                'glpi_tickets.is_deleted'              => 0,
                            ] + getEntitiesRestrictCriteria(self::getTable())
                        );
                        break;

                    case SLA::class:
                        $nb = countElementsInTable(
                            'glpi_tickets',
                            [
                                'OR'  => [
                                    'slas_id_tto'  => $item->getID(),
                                    'slas_id_ttr'  => $item->getID(),
                                ],
                                'is_deleted' => 0,
                            ]
                        );
                        break;

                    case OLA::class:
                        $nb = countElementsInTable(
                            Item_Ola::getTable(),
                            [
                                'olas_id'  => $item->getID(),
                            ]
                        );
                        break;

                    case Group::class:
                        $nb = countElementsInTable(
                            ['glpi_tickets', 'glpi_groups_tickets'],
                            [
                                'glpi_groups_tickets.tickets_id' => new QueryIdentifier('glpi_tickets.id'),
                                'glpi_groups_tickets.groups_id'  => $item->getID(),
                                'glpi_groups_tickets.type'       => CommonITILActor::REQUESTER,
                                'glpi_tickets.is_deleted'        => 0,
                            ] + getEntitiesRestrictCriteria(self::getTable())
                        );
                        $title = __('Created tickets');
                        break;

                    default:
                        if (!$item instanceof self) {
                            // Deprecated, these items should use the Item_Ticket tab instead
                            Toolbox::deprecated("You should register the `Item_Ticket` tab instead of the `Ticket` tab");
                            return (new Item_Ticket())->getTabNameForItem($item, $withtemplate);
                        }
                        break;
                }
            }
            // Not for Ticket class
            if (!$item instanceof self) {
                return self::createTabEntry($title, $nb, $item::class);
            }
        }

        // Not check self::READALL for Ticket itself
        if ($item instanceof self) {
            $ong    = [];

            if ($item->canView()) {
                $ong[4] = static::createTabEntry(__('Statistics'), 0, null, 'ti ti-chart-pie');
            }
            return $ong;
        }

        return '';
    }


    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {

        switch (get_class($item)) {
            case self::class:
                switch ($tabnum) {
                    case 4:
                        $item->showStats();
                        break;
                }
                break;

            case User::class:
            case Group::class:
            case SLA::class:
            case OLA::class:
                return self::showListForItem($item, $withtemplate);
            default:
                Toolbox::deprecated("You should register the `Item_Ticket` tab instead of the `Ticket` tab");
                return Item_Ticket::displayTabContentForItem($item, $tabnum, $withtemplate);
        }
        return true;
    }


    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);

        if (Session::getCurrentInterface() == 'central') {
            $this->addStandardTab(self::class, $tabs, $options);
            $this->addStandardTab(TicketValidation::class, $tabs, $options);
            $this->addStandardTab(KnowbaseItem_Item::class, $tabs, $options);
            $this->addStandardTab(Item_Ticket::class, $tabs, $options);

            if ($this->hasImpactTab()) {
                $this->addStandardTab(Impact::class, $tabs, $options);
            }

            $this->addStandardTab(TicketCost::class, $tabs, $options);
            $this->addStandardTab(Itil_Project::class, $tabs, $options);
            $this->addStandardTab(ProjectTask_Ticket::class, $tabs, $options);
            $this->addStandardTab(Problem_Ticket::class, $tabs, $options);
            $this->addStandardTab(Change_Ticket::class, $tabs, $options);
            $this->addStandardTab(Ticket_Contract::class, $tabs, $options);
            $this->addStandardTab(Log::class, $tabs, $options);
        }

        return $tabs;
    }


    /**
     * Retrieve data of the hardware linked to the ticket if exists
     *
     * @return void
     **/
    public function getAdditionalDatas()
    {

        $this->hardwaredatas = [];

        if (!empty($this->fields["id"])) {
            $item_ticket = new Item_Ticket();
            $data = $item_ticket->find(['tickets_id' => $this->fields["id"]]);

            foreach ($data as $val) {
                if (!empty($val["itemtype"]) && ($item = getItemForItemtype($val["itemtype"]))) {
                    if ($item->getFromDB($val["items_id"])) {
                        $this->hardwaredatas[] = $item;
                    }
                }
            }
        }
    }


    public function cleanDBonPurge()
    {
        global $DB;

        // OlaLevel_Ticket does not extends CommonDBConnexity
        $olaLevel_ticket = new OlaLevel_Ticket();
        $olaLevel_ticket->deleteForTicket($this->fields['id'], SLM::TTO);
        $olaLevel_ticket->deleteForTicket($this->fields['id'], SLM::TTR);

        // SlaLevel_Ticket does not extends CommonDBConnexity
        $slaLevel_ticket = new SlaLevel_Ticket();
        $slaLevel_ticket->deleteForTicket($this->fields['id'], SLM::TTO);
        $slaLevel_ticket->deleteForTicket($this->fields['id'], SLM::TTR);

        // TicketSatisfaction does not extends CommonDBConnexity
        $tf = new TicketSatisfaction();
        $tf->deleteByCriteria(['tickets_id' => $this->fields['id']]);

        // CommonITILTask does not extends CommonDBConnexity
        $tt = new TicketTask();
        $tt->deleteByCriteria(['tickets_id' => $this->fields['id']]);

        // sourceof_items_id / sourceitems_id are not named properly for foreign keys so they cannot be handled by relation.constant.php
        $DB->update(
            ITILFollowup::getTable(),
            ['sourceof_items_id' => 0],
            ['sourceof_items_id' => $this->fields['id']]
        );
        $DB->update(
            ITILFollowup::getTable(),
            ['sourceitems_id' => 0],
            ['sourceitems_id' => $this->fields['id']]
        );
        $DB->update(
            TicketTask::getTable(),
            ['sourceof_items_id' => 0],
            ['sourceof_items_id' => $this->fields['id']]
        );
        $DB->update(
            TicketTask::getTable(),
            ['sourceitems_id' => 0],
            ['sourceitems_id' => $this->fields['id']]
        );

        $this->deleteChildrenAndRelationsFromDb(
            [
                Change_Ticket::class,
                Item_Ticket::class,
                Problem_Ticket::class,
                ProjectTask_Ticket::class,
                TicketCost::class,
                Ticket_Contract::class,
                Ticket_Ticket::class,
                TicketValidationStep::class,
                TicketValidation::class,
            ]
        );

        parent::cleanDBonPurge();
    }


    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    #[Override]
    public function prepareInputForClone($input)
    {
        $input = parent::prepareInputForClone($input);
        // The status reflects the escalation history of the source ticket
        unset($input['slastatuses_id']);

        return $input;
    }

    public function prepareInputForUpdate($input)
    {
        $this->failsWithOlaRemovedFields($input);

        $input = $this->transformActorsInput($input);
        $input = $this->transformOlasInputForBackwardCompatibility($input);

        // Get ticket : need for comparison
        $this->getFromDB($input['id']);

        // Clean new lines before passing to rules
        if (isset($input["content"])) {
            $input["content"] = str_replace("\r\n", "\n", $input['content']);
        }

        // automatic recalculate if user changes urgency or technician change impact
        $canpriority               = Session::haveRight(self::$rightname, self::CHANGEPRIORITY);
        if (
            (
                (isset($input['urgency']) && $input['urgency'] != $this->fields['urgency'])
                || (isset($input['impact']) && $input['impact'] != $this->fields['impact'])
            )
            && (!$canpriority || !isset($input['priority']))
        ) {
            if (!isset($input['urgency'])) {
                $input['urgency'] = $this->fields['urgency'];
            }
            if (!isset($input['impact'])) {
                $input['impact'] = $this->fields['impact'];
            }
            $input['priority'] = self::computePriority((int) $input['urgency'], (int) $input['impact']);
        }

        // Security checks
        if (
            !Session::isCron()
            && !Session::haveRight(self::$rightname, self::ASSIGN)
        ) {
            if (
                isset($input["_itil_assign"])
                && isset($input['_itil_assign']['_type'])
                && ($input['_itil_assign']['_type'] == 'user')
            ) {
                // must own_ticket to grab a non assign ticket
                if ($this->countUsers(CommonITILActor::ASSIGN) == 0) {
                    if (
                        (!Session::haveRightsOr(self::$rightname, [self::STEAL, self::OWN]))
                        || !isset($input["_itil_assign"]['users_id'])
                        || ($input["_itil_assign"]['users_id'] != Session::getLoginUserID())
                    ) {
                        unset($input["_itil_assign"]);
                    }
                } else {
                    // Can not steal or can steal and not assign to me
                    if (
                        !Session::haveRight(self::$rightname, self::STEAL)
                        || !isset($input["_itil_assign"]['users_id'])
                        || ($input["_itil_assign"]['users_id'] != Session::getLoginUserID())
                    ) {
                        unset($input["_itil_assign"]);
                    }
                }
            }

            // No supplier assign
            if (
                isset($input["_itil_assign"])
                && isset($input['_itil_assign']['_type'])
                && ($input['_itil_assign']['_type'] == 'supplier')
            ) {
                unset($input["_itil_assign"]);
            }

            // No group
            if (
                isset($input["_itil_assign"])
                && isset($input['_itil_assign']['_type'])
                && ($input['_itil_assign']['_type'] == 'group')
            ) {
                unset($input["_itil_assign"]);
            }
        }

        $can_assign_slm = Session::haveRight(SLM::$rightname, SLM::RIGHT_ASSIGN);
        if (!$can_assign_slm) {
            foreach ([SLM::TTR, SLM::TTO] as $slmType) {
                [$dateField, $slaField] = SLA::getFieldNames($slmType);
                unset($input[$dateField], $input[$slaField]);
            }
            if (!$this->is_sla_level_update) {
                // Escalation levels may run in the session of a user without this right
                unset($input['slastatuses_id']);
            }
        }

        //must be handled here for tickets. @see CommonITILObject::prepareInputForUpdate()
        $input = $this->handleTemplateFields($input);
        if ($input === false) {
            return false;
        }

        if (isset($input['entities_id'])) {
            $entid = $input['entities_id'];
        } else {
            $entid = $this->fields['entities_id'];
        }

        // Set _contract_type for rules
        $input['_contract_types'] = [];
        $contracts_link = Ticket_Contract::getListForItem($this);
        foreach ($contracts_link as $contract_link) {
            // Load linked contract
            $contract = Contract::getById($contract_link['id']);
            if (!$contract) {
                continue;
            }

            // Check if contract has a linked type
            $contract_type_id = $contract->fields[ContractType::getForeignKeyField()];
            if (!$contract_type_id) {
                continue;
            }

            $input['_contract_types'][$contract_type_id] = $contract_type_id;
        }

        $this->processRules(RuleTicket::ONUPDATE, $input, $entid);

        if (isset($input['content'])) {
            if (isset($input['_filename']) || isset($input['_content'])) {
                $input['_disablenotif'] = true;
            }
        }

        $input = parent::prepareInputForUpdate($input);
        if (is_array($input) && array_key_exists('_skip_rules', $input)) {
            unset($input['_skip_rules']);
        }
        return $input;
    }


    /**
     *  SLA affect by rules : reset time_to_resolve and time_to_own
     *  Manual SLA defined : reset time_to_resolve and time_to_own
     *  No manual SLA and due date defined : reset auto SLA
     *
     *  @since 9.1
     *
     * @param SLM::TTO|SLM::TTR $type
     * @param array $input
     * @param array $manual_slas_id
     *
     * @return void
     */
    public function slaAffect($type, &$input, $manual_slas_id)
    {

        [$dateField, $slaField] = SLA::getFieldNames($type);

        // Restore slas
        if (
            isset($manual_slas_id[$type])
            && !isset($input['_' . $slaField])
        ) {
            $input[$slaField] = $manual_slas_id[$type];
        }

        // Ticket update
        if (isset($this->fields['id']) && $this->fields['id'] > 0) {
            if (
                !isset($manual_slas_id[$type])
                && isset($input[$slaField]) && ($input[$slaField] > 0)
                && ($input[$slaField] != $this->fields[$slaField])
            ) {
                if (isset($input[$dateField])) {
                    // Unset due date
                    unset($input[$dateField]);
                }
            }

            if (
                isset($input[$slaField]) && ($input[$slaField] > 0)
                && ($input[$slaField] != $this->fields[$slaField])
            ) {
                $date = $this->fields['date'];
                /// Use updated date if also done
                if (isset($input["date"])) {
                    $date = $input["date"];
                }
                // Get datas to initialize SLA and set it
                $sla_data = $this->getDatasToAddSLA(
                    $input[$slaField],
                    $this->fields['entities_id'],
                    $date,
                    $type
                );
                if (count($sla_data)) {
                    foreach ($sla_data as $key => $val) {
                        $input[$key] = $val;
                    }
                }
            }
        } else { // Ticket add
            if (
                !isset($manual_slas_id[$type])
                && isset($input[$dateField]) && ($input[$dateField] != 'NULL')
            ) {
                // Valid due date
                if ($input[$dateField] >= $input['date']) {
                    if (isset($input[$slaField])) {
                        unset($input[$slaField]);
                    }
                } else {
                    // Unset due date
                    unset($input[$dateField]);
                }
            }

            if (isset($input[$slaField]) && ($input[$slaField] > 0)) {
                // Get datas to initialize SLA and set it
                $sla_data = $this->getDatasToAddSLA(
                    $input[$slaField],
                    $input['entities_id'],
                    $input['date'],
                    $type
                );
                if (count($sla_data)) {
                    foreach ($sla_data as $key => $val) {
                        $input[$key] = $val;
                    }
                }
            }
        }
    }

    /**
     * Manage SLA level escalation
     *
     * Set escalation level for the ticket (or delete it)
     *
     * @since 9.1
     *
     * @param int $slas_id
     *
     * @return void
     **/
    public function manageSlaLevel($slas_id)
    {

        // Add first level in working table
        $slalevels_id = SlaLevel::getFirstSlaLevel($slas_id);

        $sla = new SLA();
        $in_db = $sla->getFromDB($slas_id);
        if (!$in_db) {
            return;
        }

        if (!in_array($this->fields['status'], static::getReopenableStatusArray())) {
            $sla->clearInvalidLevels($this->fields['id']);
            $calendars_id = Entity::getUsedConfig(
                'calendars_strategy',
                $this->fields['entities_id'],
                'calendars_id',
                0
            );
            $sla->setTicketCalendar($calendars_id);
            $sla->addLevelToDo($this, $slalevels_id);
        }
        SlaLevel_Ticket::replayForTicket($this->getID(), $sla->fields['type']);
    }

    /**
     * Manage OLA level escalation
     *
     * - (re)schedule the level to do in table OlaLevel_Ticket (dates may have changed)
     * - replayForTicket
     *
     * Levels are suspended while the ticket is in the trash or its status is in getReopenableStatusArray():
     * the pending level is kept, then rescheduled and replayed when the ticket is resumed (@see OlaLevel_Ticket::doLevelForTicket()).
     *
     * @param int  $olas_id
     * @param bool $first_level Start from the first level (OLA newly associated to the ticket),
     *                          otherwise only reschedule the pending level, previous levels have already been executed.
     *
     * @return void
     *
     * @since 9.1
     */
    public function manageOlaLevel($olas_id, bool $first_level = false)
    {
        $ola = new OLA();
        $in_db = $ola->getFromDB($olas_id);
        if (!$in_db) {
            return;
        }

        // Suspended levels: keep the pending level as is, but schedule the first level of a newly associated OLA
        // (not for a closed ticket or a completed OLA: the pending level is removed, as the OLA may no longer be recomputed)
        $suspended = $this->areOlaLevelsSuspended();
        $completed = countElementsInTable(Item_Ola::getTable(), [
            'olas_id'  => $olas_id,
            'items_id' => $this->getID(),
            'itemtype' => self::class,
            'NOT'      => ['end_time' => null],
        ]) > 0;
        if ($first_level || !$suspended || $completed) {
            $level_ticket = new OlaLevel_Ticket();
            $ola_levels_todo = $this->getOlaLevelsToDoCriteria((int) $olas_id);
            $olalevels_id = $first_level
                ? OlaLevel::getFirstOlaLevel($olas_id)
                : (current($level_ticket->find($ola_levels_todo, [], 1))['olalevels_id'] ?? 0);
            $level_ticket->deleteByCriteria($ola_levels_todo);
            if ($olalevels_id) {
                $calendars_id = Entity::getUsedConfig(
                    'calendars_strategy',
                    $this->fields['entities_id'],
                    'calendars_id',
                    0
                );
                $ola->setTicketCalendar($calendars_id);
                $ola->addLevelToDo($this, $olalevels_id, $olas_id);
            }
        }

        if (!$suspended) {
            OlaLevel_Ticket::replayForTicket($this->getID(), $ola->fields['type'], (int) $olas_id);
        }
    }

    /**
     * Are the OLA levels of this ticket suspended (ticket in the trash or waiting, solution not validated, ...)?
     * The pending level is kept and rescheduled when the ticket is resumed.
     */
    public function areOlaLevelsSuspended(): bool
    {
        return !$this->isClosed()
            && ($this->isDeleted() || in_array($this->fields['status'], static::getReopenableStatusArray()));
    }

    /**
     * Criteria of the OLA levels to do of this ticket for an OLA
     *
     * @return array<string, mixed>
     */
    private function getOlaLevelsToDoCriteria(int $olas_id): array
    {
        return [
            'tickets_id'   => $this->getID(),
            'olalevels_id' => new QuerySubQuery([
                'SELECT' => 'id',
                'FROM'   => OlaLevel::getTable(),
                'WHERE'  => ['olas_id' => $olas_id],
            ]),
        ];
    }

    public function pre_updateInDB()
    {

        if (
            !$this->isTakeIntoAccountComputationBlocked($this->input)
            && !$this->isAlreadyTakenIntoAccount()
            && $this->canTakeIntoAccount()
            && !$this->isNew()
        ) {
            $this->updates[]                            = "takeintoaccountdate";
            $this->fields['takeintoaccountdate']        = Session::getCurrentTime();
            $this->updates[]                            = "takeintoaccount_delay_stat";
            $this->fields['takeintoaccount_delay_stat'] = $this->computeTakeIntoAccountDelayStat();
        }

        if (
            in_array("takeintoaccount_delay_stat", $this->updates)
            && $this->fields['takeintoaccount_delay_stat'] == 0
        ) {
            if (!in_array("takeintoaccountdate", $this->updates)) {
                $this->updates[] = "takeintoaccountdate";
            }
            $this->fields["takeintoaccountdate"] = null;
        }

        parent::pre_updateInDB();
    }


    /**
     * Compute take into account stat of the current ticket
     *
     * @return int
     */
    public function computeTakeIntoAccountDelayStat()
    {

        if (
            isset($this->fields['id'])
            && !empty($this->fields['date'])
        ) {
            // Use SLA TTO calendar
            $calendars_id = $this->getCalendar(SLM::TTO);
            $calendar     = new Calendar();
            // Using calendar
            if (($calendars_id > 0) && $calendar->getFromDB($calendars_id)) {
                return max(1, $calendar->getActiveTimeBetween(
                    $this->fields['date'],
                    Session::getCurrentTime()
                ));
            }
            // Not calendar defined
            return max(1, strtotime(Session::getCurrentTime()) - strtotime($this->fields['date']));
        }
        return 0;
    }

    private function handleContractInputs(): void
    {
        $contracts_id = $this->input['_contracts_id'] ?? 0;
        if (!is_array($contracts_id)) {
            $contracts_id = [$contracts_id];
        }
        $contracts_id = array_filter($contracts_id, static fn($val) => ((int) $val > 0));
        $ticketcontract = new Ticket_Contract();
        foreach ($contracts_id as $contract_id) {
            $ticketcontract->add([
                'contracts_id' => $contract_id,
                'tickets_id'   => $this->getID(),
            ]);
        }
    }

    public function post_updateItem($history = true)
    {
        global $CFG_GLPI;

        // $new_assigned_groups & $new_assigned_users are used to recompute OLA
        $new_assigned_groups = $this->input['_groups_id_assign'] ?? [];
        if (!is_array($new_assigned_groups)) {
            $new_assigned_groups = [$new_assigned_groups];
        }
        $new_assigned_users = $this->input['_users_id_assign'] ?? [];
        if (!is_array($new_assigned_users)) {
            $new_assigned_users = [$new_assigned_users];
        }

        parent::post_updateItem($history);

        // Put same status on duplicated tickets when solving or closing (autoclose on solve)
        if (
            isset($this->input['status'])
            && in_array('status', $this->updates)
            && (in_array($this->input['status'], static::getSolvedStatusArray())
              || in_array($this->input['status'], static::getClosedStatusArray()))
        ) {
            CommonITILObject_CommonITILObject::manageLinksOnChange(self::class, $this->getID(), [
                'status'       => $this->input['status'],
            ]);
        }

        $donotif = count($this->updates);

        if (isset($this->input['_forcenotif'])) {
            $donotif = true;
        }

        // Update SLA
        foreach ([SLM::TTR, SLM::TTO] as $slmType) {
            [$dateField, $slaField] = SLA::getFieldNames($slmType);
            if (
                in_array($slaField, $this->updates)
                && ($this->fields[$slaField] > 0)
            ) {
                $this->manageSlaLevel($this->fields[$slaField]);
            }
        }

        $this->updateOlaAssociations(false);
        if (!isset($this->input['_auto_update'])) {
            $this->recomputeOlas($new_assigned_groups, $new_assigned_users);
        }

        // Update Ticket Tco
        if (count($this->updates)) {
            if (
                in_array("actiontime", $this->updates)
                || in_array("cost_time", $this->updates)
                || in_array("cost_fixed", $this->updates)
                || in_array("cost_material", $this->updates)
            ) {
                if (!empty($this->input["items_id"])) {
                    foreach ($this->input["items_id"] as $itemtype => $items) {
                        foreach ($items as $items_id) {
                            if ($itemtype && ($item = getItemForItemtype($itemtype))) {
                                if ($item->getFromDB($items_id)) {
                                    $newinput               = [];
                                    $newinput['id']         = $items_id;
                                    $newinput['ticket_tco'] = self::computeTco($item);
                                    $item->update($newinput);
                                }
                            }
                        }
                    }
                }
            }

            $donotif                 = true;
        }

        if (isset($this->input['_disablenotif'])) {
            $donotif = false;
        }

        if ($donotif && $CFG_GLPI["use_notifications"]) {
            $mailtype = "update";

            if (
                isset($this->input["status"])
                && $this->input["status"]
                && in_array("status", $this->updates)
                && in_array($this->input["status"], static::getSolvedStatusArray())
            ) {
                $mailtype = "solved";
            }

            if (
                isset($this->input["status"])
                && $this->input["status"]
                && in_array("status", $this->updates)
                && in_array($this->input["status"], static::getClosedStatusArray())
            ) {
                $mailtype = "closed";
            }
            // to know if a solution is approved or not
            if (
                (isset($this->input['solvedate']) && ($this->input['solvedate'] == 'NULL')
                && isset($this->oldvalues['solvedate']) && $this->oldvalues['solvedate'])
                && (isset($this->input['status'])
                 && ($this->input['status'] != $this->oldvalues['status'])
                 && ($this->oldvalues['status'] == self::SOLVED))
            ) {
                $mailtype = "rejectsolution";
            }

            // Read again ticket to be sure that all data are up to date
            $this->getFromDB($this->fields['id']);
            $trigger = $this->input['_trigger'] ?? null;
            NotificationEvent::raiseEvent($mailtype, $this, [], $trigger);
        }

        $this->handleSatisfactionSurveyOnUpdate();

        // Add linked contract
        $this->handleContractInputs();

        // Add linked project
        $projects_ids = $this->input['_projects_id'] ?? [];
        foreach ($projects_ids as $projects_id) {
            if ($projects_id) {
                $itil_project = new Itil_Project();
                $itil_project->add([
                    'projects_id' => $projects_id,
                    'itemtype'   => Ticket::class,
                    'items_id'   => $this->getID(),
                ]);
            }
        }
    }


    public function prepareInputForAdd($input)
    {
        $this->failsWithOlaRemovedFields($input);

        // Standard clean datas
        $input =  parent::prepareInputForAdd($input);
        if ($input === false) {
            return false;
        }

        $input = $this->transformOlasInputForBackwardCompatibility($input);

        if (!isset($input["requesttypes_id"])) {
            $input["requesttypes_id"] = RequestType::getDefault('helpdesk');
        }

        if (!isset($input['global_validation'])) {
            $input['global_validation'] = CommonITILValidation::NONE;
        }

        // Set additional default dropdown
        $dropdown_fields = ['_locations_id_of_requester', '_locations_id_of_item'];
        foreach ($dropdown_fields as $field) {
            if (!isset($input[$field])) {
                $input[$field] = 0;
            }
        }
        if (!isset($input['itemtype']) || !isset($input['items_id']) || $input['items_id'] <= 0) {
            $input['itemtype'] = '';
        }

        // Get first item location
        $item = null;
        if (
            isset($input["items_id"])
            && is_array($input["items_id"])
            && (count($input["items_id"]) > 0)
        ) {
            $infocom = new Infocom();
            foreach ($input["items_id"] as $itemtype => $items) {
                foreach ($items as $items_id) {
                    if ($item = getItemForItemtype($itemtype)) {
                        $item->getFromDB($items_id);
                        $input['_states_id_of_item']    = $item->fields['states_id'] ?? null;
                        $input['_locations_id_of_item'] = $item->fields['locations_id'] ?? null;
                        if ($infocom->getFromDBforDevice($itemtype, $items_id)) {
                            $input['items_businesscriticities']
                             = Dropdown::getDropdownName(
                                 'glpi_businesscriticities',
                                 $infocom->fields['businesscriticities_id']
                             );
                        }
                        break(2);
                    }
                }
            }
        }

        $can_assign_slm = Session::haveRight(SLM::$rightname, SLM::RIGHT_ASSIGN);
        if (!$can_assign_slm) {
            foreach ([SLM::TTR, SLM::TTO] as $slmType) {
                [$dateField, $slaField] = SLA::getFieldNames($slmType);
                unset($input[$dateField], $input[$slaField]);
            }
            unset($input['slastatuses_id']);
        }

        // Set default contract if not specified
        if (
            (!isset($input['_contracts_id']) || (int) $input['_contracts_id'] == 0)
            && (!isset($input['_skip_default_contract']) || $input['_skip_default_contract'] === false)
        ) {
            $input['_contracts_id'] = Entity::getDefaultContract($this->input['entities_id'] ?? 0);
        }

        // Set _contract_type for rules
        $contracts_id = $input['_contracts_id'];
        if ($contracts_id) {
            $contract = Contract::getById($contracts_id);

            if ($contract && $contract_type_id = $contract->fields[ContractType::getForeignKeyField()]) {
                $input['_contract_types'][$contract_type_id] = $contract_type_id;
            }
        }

        $this->processRules(RuleTicket::ONADD, $input);

        if (
            isset($input['_users_id_requester_notif'])
            && isset($input['_users_id_requester_notif']['alternative_email'])
            && is_array($input['_users_id_requester_notif']['alternative_email'])
        ) {
            foreach ($input['_users_id_requester_notif']['alternative_email'] as $email) {
                if ($email && !NotificationMailing::isUserAddressValid($email)) {
                    Session::addMessageAfterRedirect(
                        htmlescape(sprintf(__('Invalid email address %s'), $email)),
                        false,
                        ERROR
                    );
                    return false;
                }
            }
        }

        if (!isset($input['_skip_auto_assign']) || $input['_skip_auto_assign'] === false) {
            // Manage auto assign
            $auto_assign_mode = Entity::getUsedConfig('auto_assign_mode', $input['entities_id']);

            switch ($auto_assign_mode) {
                case Entity::CONFIG_NEVER:
                    break;

                case Entity::AUTO_ASSIGN_HARDWARE_CATEGORY:
                    // Auto assign tech/group from hardware
                    $input = $this->setTechAndGroupFromHardware($input, $item);
                    // Auto assign tech/group from Category
                    $input = $this->setTechAndGroupFromItilCategory($input);
                    break;

                case Entity::AUTO_ASSIGN_CATEGORY_HARDWARE:
                    // Auto assign tech/group from Category
                    $input = $this->setTechAndGroupFromItilCategory($input);
                    // Auto assign tech/group from hardware
                    $input = $this->setTechAndGroupFromHardware($input, $item);
                    break;
            }
        }

        // auto set type if not set
        if (!isset($input["type"])) {
            $input['type'] = Entity::getUsedConfig(
                'tickettype',
                $input['entities_id'],
                '',
                Ticket::INCIDENT_TYPE
            );
        }

        if (
            !isset($input[TicketTemplate::getForeignKeyField()])
            && (int) $input['itilcategories_id'] > 0
        ) {
            $tt = $this->getITILTemplateFromInput($input);
            if ($tt !== null && $tt->getID() > 0) {
                $input[TicketTemplate::getForeignKeyField()] = $tt->getID();
            }
        }

        return $input;
    }


    public function post_addItem()
    {
        // Log this event
        $username = 'anonymous';
        if (isset($_SESSION["glpiname"])) {
            $username = $_SESSION["glpiname"];
        }
        Event::log(
            $this->fields['id'],
            "ticket",
            4,
            "tracking",
            sprintf(
                __('%1$s adds the item %2$s'),
                $username,
                $this->fields['id']
            )
        );

        if (
            isset($this->input["_followup"])
            && is_array($this->input["_followup"])
            && isset($this->input["_followup"]['content'])
            && ((string) $this->input["_followup"]['content']) !== ''
        ) {
            $fup  = new ITILFollowup();
            $type = "new";
            if (isset($this->fields["status"]) && ($this->fields["status"] == self::SOLVED)) {
                $type = "solved";
            }
            $toadd = ['type'       => $type,
                'items_id' => $this->fields['id'],
                'itemtype' => Ticket::class,
            ];

            $toadd["content"] = $this->input["_followup"]['content'];

            if (isset($this->input["_followup"]['is_private'])) {
                $toadd["is_private"] = $this->input["_followup"]['is_private'];
            }

            $fup->add($toadd);
        }

        if (
            (isset($this->input["plan"]) && count($this->input["plan"]))
            || (isset($this->input["actiontime"]) && ($this->input["actiontime"] > 0))
        ) {
            $task = new TicketTask();
            $type = "new";
            if (isset($this->fields["status"]) && ($this->fields["status"]  == self::SOLVED)) {
                $type = "solved";
            }
            $toadd = ["type"        => $type,
                "tickets_id"   => $this->fields['id'],
                "actiontime"   => $this->input["actiontime"],
                "state"        => Planning::DONE,
                "content"      => __("Auto-created task"),
            ];

            if (isset($this->input["plan"]) && count($this->input["plan"])) {
                $toadd["plan"] = $this->input["plan"];
            }

            if (isset($_SESSION['glpitask_private'])) {
                $toadd['is_private'] = $_SESSION['glpitask_private'];
            }

            $task->add($toadd);
        }

        $ticket_ticket = new Ticket_Ticket();
        // From mailcollector : do not check rights
        if (isset($this->input["_linkedto"])) {
            $input2 = [
                'tickets_id_1' => $this->fields['id'],
                'tickets_id_2' => $this->input["_linkedto"],
                'link'         => CommonITILObject_CommonITILObject::LINK_TO,
            ];
            $ticket_ticket->add($input2);
        }

        // Manage SLA / OLA Level : add actions
        foreach ([SLM::TTR, SLM::TTO] as $slmType) {
            [$dateField, $slaField] = SLA::getFieldNames($slmType);
            if (isset($this->input[$slaField]) && ($this->input[$slaField] > 0)) {
                $this->manageSlaLevel($this->input[$slaField]);
            }
        }

        $this->updateOlaAssociations(true);

        // Add project task link if needed
        if (isset($this->input['_projecttasks_id'])) {
            $projecttask = new ProjectTask();
            if ($projecttask->getFromDB($this->input['_projecttasks_id'])) {
                $pt = new ProjectTask_Ticket();
                $pt->add(['projecttasks_id' => $this->input['_projecttasks_id'],
                    'tickets_id'      => $this->fields['id'],
                ]);
            }
        }

        if (isset($this->input['_promoted_fup_id']) && $this->input['_promoted_fup_id'] > 0) {
            $fup = new ITILFollowup();
            $fup->getFromDB($this->input['_promoted_fup_id']);
            $fup->update([
                'id'                 => $this->input['_promoted_fup_id'],
                'sourceof_items_id'  => $this->getID(),
            ]);
            Event::log(
                $this->getID(),
                "ticket",
                4,
                "tracking",
                sprintf(__('%s promotes a followup from ticket %s'), $_SESSION["glpiname"], $fup->fields['items_id'])
            );
        }

        if (isset($this->input['_promoted_task_id']) && $this->input['_promoted_task_id'] > 0) {
            $tickettask = new TicketTask();
            $tickettask->getFromDB($this->input['_promoted_task_id']);
            $tickettask->update([
                'id'                => $this->input['_promoted_task_id'],
                'sourceof_items_id' => $this->getID(),
            ]);
            Event::log(
                $this->getID(),
                "ticket",
                4,
                "tracking",
                sprintf(__('%s promotes a task from ticket %s'), $_SESSION["glpiname"], $tickettask->fields['tickets_id'])
            );
        }

        // Add linked contract
        $this->handleContractInputs();

        // Add linked project
        $projects_ids = $this->input['_projects_id'] ?? [];
        foreach ($projects_ids as $projects_id) {
            if ($projects_id) {
                $itil_project = new Itil_Project();
                $itil_project->add([
                    'projects_id' => $projects_id,
                    'itemtype'   => Ticket::class,
                    'items_id'   => $this->getID(),
                ]);
            }
        }

        parent::post_addItem();

        $this->handleNewItemNotifications();
    }


    /**
     * Get active or solved tickets for a hardware last X days
     *
     * @param class-string<CommonDBTM> $itemtype Item type
     * @param int $items_id  ID of the Item
     * @param int $days day number
     *
     * @return array
     */
    public function getActiveOrSolvedLastDaysTicketsForItem($itemtype, $items_id, $days)
    {
        return $this->getActiveOrSolvedLastDaysForItem($itemtype, $items_id, $days);
    }


    /**
     * Count active tickets for an hardware
     *
     * @param class-string<CommonDBTM> $itemtype Item type
     * @param int $items_id ID of the Item
     *
     * @return int
     */
    public function countActiveTicketsForItem($itemtype, $items_id)
    {
        global $DB;

        $result = $DB->request([
            'COUNT'     => 'cpt',
            'FROM'      => $this->getTable(),
            'LEFT JOIN' => [
                'glpi_items_tickets' => [
                    'ON' => [
                        'glpi_items_tickets' => 'tickets_id',
                        $this->getTable()    => 'id',
                    ],
                ],
            ],
            'WHERE'     => [
                'glpi_items_tickets.itemtype' => $itemtype,
                'glpi_items_tickets.items_id' => $items_id,
                'NOT'                         => [
                    $this->getTable() . '.status' => array_merge(
                        static::getSolvedStatusArray(),
                        static::getClosedStatusArray()
                    ),
                ],
            ],
        ])->current();
        return $result['cpt'];
    }

    /**
     * Get active tickets for an item
     *
     * @since 9.5
     *
     * @param string $itemtype     Item type
     * @param int $items_id    ID of the Item
     * @param int $type         Type of the tickets (incident or request)
     *
     * @return DBmysqlIterator
     */
    public function getActiveTicketsForItem($itemtype, $items_id, $type)
    {
        global $DB;

        return $DB->request([
            'SELECT'    => [
                $this->getTable() . '.id',
                $this->getTable() . '.name',
                $this->getTable() . '.priority',
            ],
            'FROM'      => $this->getTable(),
            'LEFT JOIN' => [
                'glpi_items_tickets' => [
                    'ON' => [
                        'glpi_items_tickets' => 'tickets_id',
                        $this->getTable()    => 'id',
                    ],
                ],
            ],
            'WHERE'     => [
                'glpi_items_tickets.itemtype'    => $itemtype,
                'glpi_items_tickets.items_id'    => $items_id,
                $this->getTable() . '.is_deleted' => 0,
                $this->getTable() . '.type'      => $type,
                'NOT'                         => [
                    $this->getTable() . '.status' => array_merge(
                        static::getSolvedStatusArray(),
                        static::getClosedStatusArray()
                    ),
                ],
            ],
        ]);
    }

    /**
     * Count solved tickets for a hardware last X days
     *
     * @since 0.83
     *
     * @param class-string<CommonDBTM> $itemtype Item type
     * @param int $items_id ID of the Item
     * @param int $days day number
     *
     * @return int
     */
    public function countSolvedTicketsForItemLastDays($itemtype, $items_id, $days)
    {
        global $DB;

        $result = $DB->request([
            'COUNT'     => 'cpt',
            'FROM'      => $this->getTable(),
            'LEFT JOIN' => [
                'glpi_items_tickets' => [
                    'ON' => [
                        'glpi_items_tickets' => 'tickets_id',
                        $this->getTable()    => 'id',
                    ],
                ],
            ],
            'WHERE'     => [
                'glpi_items_tickets.itemtype' => $itemtype,
                'glpi_items_tickets.items_id' => $items_id,
                $this->getTable() . '.status' => array_merge(
                    static::getSolvedStatusArray(),
                    static::getClosedStatusArray()
                ),
                new QueryExpression(
                    QueryFunction::dateAdd(
                        date: new QueryIdentifier(static::getTable() . '.solvedate'),
                        interval: $days,
                        interval_unit: 'DAY'
                    ) . ' > ' . QueryFunction::now()
                ),
                'NOT'                         => [
                    $this->getTable() . '.solvedate' => null,
                ],
            ],
        ])->current();
        return $result['cpt'];
    }


    #[Override]
    public function updateDateMod($ID, $no_stat_computation = false, $users_id_lastupdater = 0)
    {

        if ($this->getFromDB($ID)) {
            if (
                !$no_stat_computation
                && !$this->isAlreadyTakenIntoAccount()
                && ($this->canTakeIntoAccount() || isCommandLine())
            ) {
                $this->recomputeOlas();
                $this->update(
                    [
                        'id'                         => $ID,
                        'takeintoaccount_delay_stat' => $this->computeTakeIntoAccountDelayStat(),
                        'takeintoaccountdate'        => Session::getCurrentTime(),
                        '_disablenotif'              => true,
                    ]
                );
            }

            parent::updateDateMod($ID, $no_stat_computation, $users_id_lastupdater);
            $this->recomputeOlas();
        }
    }

    public function canAddItem(string $type): bool
    {
        if ($type == Document::class) {
            return $this->canAddDocuments();
        }

        // as self::canUpdate & $this->canUpdateItem checks more general rights
        // (like STEAL or OWN),
        // we specify only the rights needed for this action
        return $this->checkEntity()
             && (Session::haveRight(self::$rightname, UPDATE)
                 || $this->canRequesterUpdateItem());
    }


    /**
     * Check if user can add followups to the ticket.
     *
     * @param int $user_id
     *
     * @return bool
     */
    public function canUserAddFollowups($user_id)
    {

        $entity_id = $this->fields['entities_id'];

        $group_user = new Group_User();
        $user_groups = $group_user->getUserGroups($user_id, ['entities_id' => $entity_id]);
        $user_groups_ids = [];
        foreach ($user_groups as $user_group) {
            $user_groups_ids[] = $user_group['id'];
        }

        $rightname = ITILFollowup::$rightname;

        return (
            (
                Profile::haveUserRight($user_id, $rightname, ITILFollowup::ADDMY, $entity_id)
                && (
                    $this->isUser(CommonITILActor::REQUESTER, $user_id)
                    || (
                        isset($this->fields['users_id_recipient'])
                        && ($this->fields['users_id_recipient'] == $user_id)
                    )
                )
            )
            || (
                Profile::haveUserRight($user_id, $rightname, ITILFollowup::ADD_AS_OBSERVER, $entity_id)
                && $this->isUser(CommonITILActor::OBSERVER, $user_id)
            )
            || Profile::haveUserRight($user_id, $rightname, ITILFollowup::ADDALLITEM, $entity_id)
            || (
                Profile::haveUserRight($user_id, $rightname, ITILFollowup::ADD_AS_GROUP, $entity_id)
                && (
                    (
                        $this->haveAGroup(CommonITILActor::REQUESTER, $user_groups_ids)
                        && Profile::haveUserRight($user_id, $rightname, ITILFollowup::ADDMY, $entity_id)
                    )
                    || (
                        $this->haveAGroup(CommonITILActor::OBSERVER, $user_groups_ids)
                        && Profile::haveUserRight($user_id, $rightname, ITILFollowup::ADD_AS_OBSERVER, $entity_id)
                    )
                )
            )
            || (
                Profile::haveUserRight($user_id, $rightname, ITILFollowup::ADD_AS_TECHNICIAN, $entity_id)
                && (
                    $this->isUser(CommonITILActor::ASSIGN, $user_id)
                    || $this->haveAGroup(CommonITILActor::ASSIGN, $user_groups_ids)
                )
            )
            || $this->isUserValidationRequested($user_id, true)
        );
    }


    /**
     * Check current user can create a ticket for another given user
     *
     * @since 9.5.4
     *
     * @param int $requester_id the user for which we want to create the ticket
     * @param int $entity_restrict check entity when search users
     *            (keep null to check with current session entities)
     *
     * @return bool
     */
    public static function canDelegateeCreateTicket(int $requester_id, ?int $entity_restrict = null): bool
    {
        // if the user is a technician, no need to check delegates
        if (Session::getCurrentInterface() == "central") {
            return true;
        }

        // if the connected user is the ticket requester, we can create
        if ($requester_id == Session::getLoginUserID()) {
            return true;
        }

        if ($entity_restrict === null) {
            $entity_restrict = Session::getActiveEntity();
        }

        // if user has no delegate groups, he can't create ticket for another user
        $delegate_groups = User::getDelegateGroupsForUser($entity_restrict);
        if (count($delegate_groups) == 0) {
            return false;
        }

        // retrieve users to check if given requester is part of them
        $users_delegatee_iterator = User::getSqlSearchResult(false, 'delegate', $entity_restrict);
        foreach ($users_delegatee_iterator as $user_data) {
            if ($user_data['id'] == $requester_id) {
                // user found
                return true;
            }
        }

        // user not found
        return false;
    }


    #[Override]
    public static function getDefaultSearchRequest(): array
    {
        // Technician don't want to be bothered by already solved items.
        // On the other hand, it make sense for helpdesk users to see their
        // own solved tickets.
        $value = Session::getCurrentInterface() == 'central' ? 'notold' : 'notclosed';
        $request = [
            'criteria' => [
                [
                    'field'      => 12, // Status
                    'searchtype' => 'equals',
                    'value'      => $value,
                ],
            ],
            'sort'     => 19, // Last update
            'order'    => 'DESC',
        ];

        return $request;
    }

    public function getSpecificMassiveActions($checkitem = null)
    {

        $actions = parent::getSpecificMassiveActions($checkitem);

        if (Session::getCurrentInterface() === 'central') {
            if (Ticket::canUpdate() && Ticket::canDelete()) {
                $actions[self::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'merge_as_followup']
                 = "<i class='ti ti-git-merge' aria-hidden='true'></i>"
                 . __s('Merge as Followup');
            }

            if (Item_Ticket::canCreate()) {
                $actions['Item_Ticket' . MassiveAction::CLASS_ACTION_SEPARATOR . 'add_item']
                = "<i class='ti ti-plus' aria-hidden='true'></i>"
                 . _sx('button', 'Add an item');
            }

            if (ITILFollowup::canCreate()) {
                $icon = ITILFollowup::getIcon();
                $actions['ITILFollowup' . MassiveAction::CLASS_ACTION_SEPARATOR . 'add_followup']
                = "<i class='" . htmlescape($icon) . "' aria-hidden='true'></i>"
                 . __s('Add a new followup');
            }

            if (TicketTask::canCreate()) {
                $icon = TicketTask::getIcon();
                $actions[self::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'add_task']
                = "<i class='" . htmlescape($icon) . "' aria-hidden='true'></i>"
                 . __s('Add a new task');
            }

            if (TicketValidation::canCreate()) {
                $icon = TicketValidation::getIcon();
                $actions['TicketValidation' . MassiveAction::CLASS_ACTION_SEPARATOR . 'submit_validation']
                = "<i class='" . htmlescape($icon) . "' aria-hidden='true'></i>"
                 . __s('Approval request');
            }

            if (Item_Ticket::canDelete()) {
                $actions['Item_Ticket' . MassiveAction::CLASS_ACTION_SEPARATOR . 'delete_item']
                = _sx('button', 'Remove an item');
            }

            if (Session::haveRight(self::$rightname, UPDATE)) {
                $actions[self::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'add_actor'] = "<i class='ti ti-user' aria-hidden='true'></i>" . __s('Add an actor');
                $actions[self::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'update_notif'] = __s('Set notifications for all actors');
                if (ProjectTask_Ticket::canCreate()) {
                    $actions['ProjectTask_Ticket' . MassiveAction::CLASS_ACTION_SEPARATOR . 'add']
                        = "<i class='ti ti-link' aria-hidden='true'></i>"
                        . _sx('button', 'Link project task');
                }
                if (Ticket_Contract::canCreate()) {
                    $actions[self::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'add_contract']
                        = "<i class='" . Contract::getIcon() . "' aria-hidden='true'></i>"
                        . _sx('button', 'Add contract');
                }

                KnowbaseItem_Item::getMassiveActionsForItemtype($actions, self::class, false, $checkitem);
            }

            if (self::canUpdate()) {
                $actions[static::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'resolve_tickets']
                = "<i class='ti ti-check' aria-hidden='true'></i>"
                . __s("Resolve selected tickets");
            }
        }

        $actions += parent::getSpecificMassiveActions($checkitem);

        return $actions;
    }


    public static function showMassiveActionsSubForm(MassiveAction $ma)
    {
        global $CFG_GLPI;

        switch ($ma->getAction()) {
            case 'merge_as_followup':
                $rand = mt_rand();
                $mergeparam = [
                    'name'         => "_mergeticket",
                    'used'         => $ma->getItems()[self::class],
                    'displaywith'  => ['id'],
                    'rand'         => $rand,
                ];
                echo "<table class='mx-auto'><tr>";
                echo "<td><label for='dropdown__mergeticket$rand'>" . htmlescape(Ticket::getTypeName(1)) . "</label></td><td colspan='3'>";
                Ticket::dropdown($mergeparam);
                echo "</td></tr><tr><td><label for='with_followups'>" . __s('Merge followups') . "</label></td><td>";
                Html::showCheckbox([
                    'name'    => 'with_followups',
                    'id'      => 'with_followups',
                    'checked' => true,
                ]);
                echo "</td><td><label for='with_documents'>" . __s('Merge documents') . "</label></td><td>";
                Html::showCheckbox([
                    'name'    => 'with_documents',
                    'id'      => 'with_documents',
                    'checked' => true,
                ]);
                echo "</td></tr><tr><td><label for='with_tasks'>" . __s('Merge tasks') . "<label></td><td>";
                Html::showCheckbox([
                    'name'    => 'with_tasks',
                    'id'      => 'with_tasks',
                    'checked' => true,
                ]);
                echo "</td><td><label for='with_actors'>" . __s('Merge actors') . "</label></td><td>";
                Html::showCheckbox([
                    'name'    => 'with_actors',
                    'id'      => 'with_actors',
                    'checked' => true,
                ]);
                echo "</td></tr><tr><td><label for='dropdown_link_type$rand'>" . __s('Link type') . "</label></td><td colspan='3'>";
                Dropdown::showFromArray('link_type', [
                    0                                                   => __('None'),
                    CommonITILObject_CommonITILObject::LINK_TO          => __('Linked to'),
                    CommonITILObject_CommonITILObject::DUPLICATE_WITH   => __('Duplicates'),
                    CommonITILObject_CommonITILObject::SON_OF           => __('Son of'),
                    CommonITILObject_CommonITILObject::PARENT_OF        => __('Parent of'),
                ], ['value' => CommonITILObject_CommonITILObject::SON_OF, 'rand' => $rand]);
                echo "</td></tr><tr><tr><td colspan='4'>";
                echo Html::submit(_x('button', 'Merge'), [
                    'name'      => 'merge',
                    'confirm'   => __('Confirm the merge? This ticket will be deleted!'),
                ]);
                echo "</td></tr></table>";
                return true;

            case 'resolve_tickets':
                $rand = mt_rand();
                $content_id = "content$rand";

                echo '<div class="horizontal-form">';

                echo '<div class="form-row">';
                $label = htmlescape(SolutionTemplate::getTypeName(1));
                echo "<label for='solution_template'>$label</label>";
                SolutionTemplate::dropdown([
                    'name'     => "solution_template",
                    'value'    => 0,
                    'rand'     => $rand,
                    'on_change' => "solutiontemplate_update{$rand}(this.value)",
                ]);
                echo Html::hidden("_render_twig", ['value' => true]);

                $JS = <<<JAVASCRIPT
               function solutiontemplate_update{$rand}(value) {
                  $.ajax({
                     url: CFG_GLPI.root_doc + '/ajax/solution.php',
                     type: 'POST',
                     data: {
                        solutiontemplates_id: value
                     }
                  }).done(function(data) {
                     setRichTextEditorContent("{$content_id}", data.content);

                     var solutiontypes_id = isNaN(parseInt(data.solutiontypes_id))
                        ? 0
                        : parseInt(data.solutiontypes_id);
                     $("#dropdown_solutiontypes_id{$rand}").trigger("setValue", solutiontypes_id);
                  });
               }
JAVASCRIPT;
                echo Html::scriptBlock($JS);
                echo '</div>'; // .form-row

                echo '<div class="form-row">';
                $label = htmlescape(SolutionType::getTypeName(1));
                echo "<label for='solutiontypes_id'>$label</label>";
                SolutionType::dropdown([
                    'name'  => 'solutiontypes_id',
                    'rand'  => $rand,
                ]);
                echo '</div>'; // .form-row

                echo '<div class="form-row-vertical">';
                $label = __s('Description');

                echo "<label for='content'>";
                echo "$label&nbsp;&nbsp;";
                echo "</label>";
                Html::textarea(['name'              => 'content',
                    'value'             => '',
                    'rand'              => $rand,
                    'editor_id'         => $content_id,
                    'enable_fileupload' => false,
                    'enable_richtext'   => true,
                    'cols'              => 12,
                    'rows'              => 80,
                ]);
                Html::addTemplateDocumentationLink(ParametersPreset::TICKET_SOLUTION);
                $parameters = ParametersPreset::getForTicketSolution();
                Html::activateUserTemplateAutocompletion(
                    'textarea[name=content]',
                    TemplateManager::computeParameters($parameters)
                );

                echo '</div>'; // .form-row

                echo '</div>'; // .horizontal-form

                echo Html::submit(__('Resolve'), [
                    'name' => 'resolve',
                ]);
                return true;

            case 'add_contract':
                Contract::dropdown([
                    'name' => 'contracts_id',
                ]);
                echo '&nbsp;';
                echo Html::submit(__('Add'), [
                    'name' => 'add_contract',
                ]);
                return true;
        }
        return parent::showMassiveActionsSubForm($ma);
    }


    public static function processMassiveActionsForOneItemtype(
        MassiveAction $ma,
        CommonDBTM $item,
        array $ids
    ) {
        switch ($ma->getAction()) {
            case 'merge_as_followup':
                $input = $ma->getInput();
                $status = [];
                $mergeparams = [
                    'linktypes' => [],
                    'link_type'  => $input['link_type'],
                ];

                if ($input['with_followups']) {
                    $mergeparams['linktypes'][] = 'ITILFollowup';
                }
                if ($input['with_tasks']) {
                    $mergeparams['linktypes'][] = 'TicketTask';
                }
                if ($input['with_documents']) {
                    $mergeparams['linktypes'][] = 'Document';
                }
                if ($input['with_actors']) {
                    $mergeparams['append_actors'] = [
                        CommonITILActor::REQUESTER,
                        CommonITILActor::OBSERVER,
                        CommonITILActor::ASSIGN,
                    ];
                } else {
                    $mergeparams['append_actors'] = [];
                }

                // /!\ rights checks are made inside the Ticket::merge() method

                Ticket::merge($input['_mergeticket'], $ids, $status, $mergeparams);
                foreach ($status as $id => $status_code) {
                    if ($status_code == 0) {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_OK);
                    } elseif ($status_code == 2) {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_NORIGHT);
                        $ma->addMessage($item->getErrorMessage(ERROR_ON_ACTION));
                    } else {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_KO);
                        $ma->addMessage($item->getErrorMessage(ERROR_ON_ACTION));
                    }
                }
                return;

            case 'resolve_tickets':
                // Skip if not tickets
                if ($item::class !== static::class) {
                    $ma->addMessage($item->getErrorMessage(ERROR_COMPAT));
                    return;
                }

                // Skip if missing update rights on problems
                if (!self::canUpdate()) {
                    $ma->addMessage($item->getErrorMessage(ERROR_RIGHT));
                    return;
                }

                // Check input
                $input = $ma->getInput();
                $mandatory_fields = [
                    'solutiontypes_id',
                    'content',
                ];
                $check_mandatory = array_intersect($mandatory_fields, array_keys($input));
                if (count($check_mandatory) != count($mandatory_fields)) {
                    $ma->addMessage(__s("Missing mandatory field in input"));
                    return;
                }

                $ticket = new self();
                $em = new ITILSolution();
                foreach ($ids as $id) {
                    // Try to load ticket
                    if (!$ticket->getFromDB($id)) {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_KO);
                        $ma->addMessage($item->getErrorMessage(ERROR_ON_ACTION));
                        continue;
                    }

                    // Check ticket is not already resolved or closed
                    $invalid_status = [
                        CommonITILObject::SOLVED,
                        CommonITILObject::CLOSED,
                    ];
                    if (in_array($ticket->fields['status'], $invalid_status)) {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_KO);
                        $ma->addMessage($item->getErrorMessage(ERROR_ON_ACTION));
                        continue;
                    }

                    // Add reference to ticket in input
                    $input['itemtype'] = static::class;
                    $input['items_id'] = $id;

                    // Check item creation right
                    if (!$em->can(-1, CREATE, $input)) {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_NORIGHT);
                        $ma->addMessage($item->getErrorMessage(ERROR_RIGHT));
                        continue;
                    }

                    // Insert new solution
                    $res = $em->add($input);

                    // Check if creation was successful
                    if ($res) {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_OK);
                    } else {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_KO);
                        $ma->addMessage($item->getErrorMessage(ERROR_ON_ACTION));
                    }
                }
                return;

            case 'add_contract':
                // Skip if wrong itemtype
                if ($item::class !== static::class) {
                    $ma->addMessage($item->getErrorMessage(ERROR_COMPAT));
                    return;
                }

                // Skip if missing update rights
                if (!self::canUpdate()) {
                    $ma->addMessage($item->getErrorMessage(ERROR_RIGHT));
                    return;
                }

                // Check input
                $input = $ma->getInput();
                $contracts_id = $input['contracts_id'] ?? 0;
                if (!$contracts_id) {
                    $ma->addMessage(__s("No contract specified"));
                    return;
                }

                $em = new Ticket_Contract();
                foreach ($ids as $id) {
                    $links = $em->find([
                        'contracts_id' => $contracts_id,
                        'tickets_id'   => $id,
                    ]);

                    // Link already exist, skip
                    if (count($links)) {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_OK);
                        continue;
                    }

                    $add_input = [
                        'contracts_id' => $contracts_id,
                        'tickets_id'   => $id,
                    ];

                    // Check item creation right
                    if (!$em->can(-1, CREATE, $add_input)) {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_NORIGHT);
                        $ma->addMessage($item->getErrorMessage(ERROR_RIGHT));
                        continue;
                    }

                    // Add link
                    $res = $em->add($add_input);

                    // Check if creation was successful
                    if ($res) {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_OK);
                    } else {
                        $ma->itemDone($item::class, $id, MassiveAction::ACTION_KO);
                        $ma->addMessage($item->getErrorMessage(ERROR_ON_ACTION));
                    }
                }
                return;
        }
        parent::processMassiveActionsForOneItemtype($ma, $item, $ids);
    }

    public function rawSearchOptions()
    {
        global $DB;

        $tab = [];

        $tab = array_merge($tab, $this->getSearchOptionsMain());

        $tab[] = [
            'id'                 => '70',
            'table'              => $this->getTable(),
            'field'              => '_virtual_age',
            'datatype'           => 'specific',
            'name'               => __('Time since opening'),
            'massiveaction'      => false,
            'nosearch'           => true,
            'nosort'             => true,
            'additionalfields'   => ['entities_id', 'date'],
        ];

        $tab[] = [
            'id'                 => '87',
            'table'              => $this->getTable(),
            'field'              => 'externalid',
            'datatype'           => 'string',
            'name'               =>  __('External ID'),
        ];

        $tab[] = [
            'id'                 => '199',
            'table'              => SlaStatus::getTable(),
            'field'              => 'name',
            'name'               => SlaStatus::getTypeName(1),
            'massiveaction'      => false,
            'datatype'           => 'dropdown',
        ];

        $tab[] = [
            'id'                 => '155',
            'table'              => $this->getTable(),
            'field'              => 'time_to_own',
            'name'               => __('Time to own'),
            'datatype'           => 'datetime',
            'maybefuture'        => true,
            'massiveaction'      => false,
            'additionalfields'   => ['date', 'status', 'takeintoaccount_delay_stat', 'takeintoaccountdate'],
        ];

        $tab[] = [
            'id'                 => '158',
            'table'              => $this->getTable(),
            'field'              => 'time_to_own',
            'name'               => __('Time to own + Progress'),
            'massiveaction'      => false,
            'nosearch'           => true,
            'additionalfields'   => ['status'],
        ];

        $tab[] = [
            'id'                 => '159',
            'table'              => 'glpi_tickets',
            'field'              => 'sla_tto_is_late',
            'name'               => __('Time to own exceeded'),
            'datatype'           => 'bool',
            'massiveaction'      => false,
            'computation'        => self::generateSLAOLAComputation('time_to_own'),
        ];

        // Minimal OLA/SLA TTO/TTR due time
        // Label is wrong, nothing to do with escalation level, and nothing to do with future (can give date in the past)
        $max_date = new QueryExpression('99999999');
        $tab[] = [
            'id'                 => '188',
            'table'              => $this->getTable(),
            'field'              => 'next_escalation_level',
            'name'               => __('Next escalation level'),
            'datatype'           => 'datetime',
            'usehaving'          => true,
            'maybefuture'        => true,
            'massiveaction'      => false,
            // Get the minimal date
            // SLA
            // - use TTO fields only if ticket not already taken into account,
            // - use TTR fields only if ticket not already solved,
            // OLA
            // - no check, we rely on field value.
            //
            // - replace NULL or not kept values with 99999999 to be sure that they will not be returned by the LEAST function,
            // - replace 99999999 by empty string to keep only valid values.
            'computation' => QueryFunction::replace(
                expression: QueryFunction::least([
                    QueryFunction::if(
                        condition: ['TABLE.takeintoaccount_delay_stat' => ['<=', 0]],
                        true_expression: QueryFunction::coalesce([new QueryIdentifier('TABLE.time_to_own'), $max_date]),
                        false_expression: $max_date
                    ),
                    QueryFunction::coalesce([
                        new QueryExpression((new QuerySubQuery(['FROM' => Item_Ola::getTable(), 'SELECT' => QueryFunction::min(new QueryIdentifier('due_time'))]))->getQuery()), $max_date,
                    ]),
                    QueryFunction::if(
                        condition: ['TABLE.solvedate' => null],
                        true_expression: QueryFunction::coalesce([new QueryIdentifier('TABLE.time_to_resolve'), $max_date]),
                        false_expression: $max_date
                    ),
                ]),
                search: new QueryExpression($DB::quoteValue($max_date)),
                replace: new QueryExpression($DB::quoteValue(''))
            ),
        ];

        $tab[] = [
            'id'                 => '14',
            'table'              => $this->getTable(),
            'field'              => 'type',
            'name'               => _n('Type', 'Types', 1),
            'searchtype'         => 'equals',
            'datatype'           => 'specific',
        ];

        $tab[] = [
            'id'                 => '13',
            'table'              => 'glpi_items_tickets',
            'field'              => 'items_id',
            'name'               => _n('Associated element', 'Associated elements', Session::getPluralNumber()),
            'datatype'           => 'specific',
            'comments'           => true,
            'nosort'             => true,
            'nosearch'           => true,
            'additionalfields'   => ['itemtype'],
            'joinparams'         => [
                'jointype'           => 'child',
            ],
            'forcegroupby'       => true,
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => '131',
            'table'              => 'glpi_items_tickets',
            'field'              => 'itemtype',
            'name'               => _n('Associated item type', 'Associated item types', Session::getPluralNumber()),
            'datatype'           => 'itemtypename',
            'itemtype_list'      => 'ticket_types',
            'nosort'             => true,
            'additionalfields'   => ['itemtype'],
            'joinparams'         => [
                'jointype'           => 'child',
            ],
            'forcegroupby'       => true,
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => '9',
            'table'              => 'glpi_requesttypes',
            'field'              => 'name',
            'name'               => RequestType::getTypeName(1),
            'datatype'           => 'dropdown',
        ];

        $tab = array_merge($tab, $this->getSearchOptionsActors());

        // --- SLA
        $tab[] = [
            'id'                 => 'sla',
            'name'               => __('SLA'),
        ];

        $tab[] = [
            'id'                 => '37',
            'table'              => 'glpi_slas',
            'field'              => 'name',
            'linkfield'          => 'slas_id_tto',
            'name'               => __('SLA') . ' ' . __('Time to own'),
            'massiveaction'      => false,
            'datatype'           => 'dropdown',
            'joinparams'         => [
                'condition'          => ['NEWTABLE.type' => SLM::TTO],
            ],
            'condition'          => ['glpi_slas.type' => SLM::TTO],
        ];

        $tab[] = [
            'id'                 => '30',
            'table'              => 'glpi_slas',
            'field'              => 'name',
            'linkfield'          => 'slas_id_ttr',
            'name'               => __('SLA') . ' ' . __('Time to resolve'),
            'massiveaction'      => false,
            'datatype'           => 'dropdown',
            'joinparams'         => [
                'condition'          => ['NEWTABLE.type' => SLM::TTR],
            ],
            'condition'          => ['glpi_slas.type' => SLM::TTR],
        ];

        $tab[] = [
            'id'                 => '32',
            'table'              => 'glpi_slalevels',
            'field'              => 'name',
            'name'               => __('SLA') . ' ' . _n('Escalation level', 'Escalation levels', 1),
            'massiveaction'      => false,
            'datatype'           => 'dropdown',
            'joinparams'         => [
                'beforejoin'         => [
                    'table'              => 'glpi_slalevels_tickets',
                    'joinparams'         => [
                        'jointype'           => 'child',
                    ],
                ],
            ],
            'forcegroupby'       => true,
        ];

        // --- OLA
        $tab[] = [
            'id'                 => 'ola',
            'name'               => __('OLA'),
        ];

        // associated OLA TTO names
        $tab[] = [
            'id'                 => '190',
            'table'              => 'glpi_olas',
            'field'              => 'name',
            'name'               =>  __('OLA') . ' ' . __('time to own'),
            'massiveaction'      => false,
            'datatype'           => 'dropdown',
            'joinparams'         => [
                'beforejoin'         => [
                    'table'              => Item_Ola::getTable(),
                    'joinparams'         => [
                        'jointype'           => 'itemtype_item',
                        'condition'          => ['NEWTABLE.ola_type' => SLM::TTO],
                    ],
                ],
            ],
            'forcegroupby'       => true,
            'condition'          => ['type' => SLM::TTO],
        ];

        // associated OLA TTO due time
        $tab[] = [
            'id' => '185',
            'table' => Item_Ola::getTable(),
            'field' => 'due_time',
            'name' => __('OLA') . ' ' . __('time to own') . ' - ' . __('due time'),
            'datatype'           => 'datetime',
            'massiveaction' => false,
            'additionalfields' => ['TABLE.status', 'TABLE.date', 'olas_id', 'waiting_time', 'end_time'],
            'joinparams' => [
                'jointype'  => 'itemtype_item',
                'condition' => ['NEWTABLE.ola_type' => SLM::TTO,],
            ],
            'forcegroupby' => true,
        ];

        // OLA TTO due time (+ Progress)
        // because filtering on items_olas is required, by type, we need to use a beforejoin
        $tab[] = [
            'id' => '186',
            'table' => Item_Ola::getTable(),
            'field' => 'due_time',
            'name' => __('OLA') . ' ' . __('time to own') . ' - ' . __('due time + progress'),
            'massiveaction' => false,
            'nosearch'           => true,
            'additionalfields' => ['TABLE.status', 'TABLE.date', 'olas_id', 'waiting_time', 'end_time'],
            'joinparams' => [
                'jointype'  => 'itemtype_item',
                'condition' => ['NEWTABLE.ola_type' => SLM::TTO,],
            ],
            'forcegroupby' => true,
        ];

        // OLA TTO exceeded
        $tab[] = [
            'id'                 => '187',
            'table'              => Item_Ola::getTable(),
            'field'              => 'is_late',
            'name'               => __('OLA') . ' ' . __('time to own exceeded'),
            'datatype'           => 'bool',
            'massiveaction'      => false,
            'computation'        => self::generateSLAOLAComputation('internal_time_to_own'),
            'joinparams' => [
                'jointype'  => 'itemtype_item',
                'condition' => ['NEWTABLE.ola_type' => SLM::TTO,],
            ],
            'forcegroupby'       => true,
            'usehaving' => true, // needed because of generateSLAOLAComputation() use a group function (max).
        ];

        // associated OLA TTR names
        $tab[] = [
            'id'                 => '191',
            'table'              => 'glpi_olas',
            'field'              => 'name',
            'name'               => __('OLA') . ' ' . __('time to resolve'),
            'massiveaction'      => false,
            'datatype'           => 'dropdown',
            'joinparams'         => [
                'beforejoin'         => [
                    'table'              => Item_Ola::getTable(),
                    'joinparams'         => [
                        'jointype'           => 'itemtype_item',
                        'condition'          => ['NEWTABLE.ola_type' => SLM::TTR],
                    ],
                ],
            ],
            'forcegroupby'       => true,
            'condition'          => ['type' => SLM::TTR],
        ];

        // associated OLA TTR due time
        $tab[] = [
            'id'                 => '180',
            'table'              => Item_Ola::getTable(),
            'field'              => 'due_time',
            'name'               => __('OLA') . ' ' . __('time to resolve') . ' - ' . __('due time'),
            'massiveaction'      => false,
            'datatype'           => 'datetime',
            'additionalfields' => ['TABLE.status', 'TABLE.date', 'olas_id', 'waiting_time', 'end_time'],
            'joinparams' => [
                'jointype'  => 'itemtype_item',
                'condition' => ['NEWTABLE.ola_type' => SLM::TTR,],
            ],
            'forcegroupby'       => true,
        ];

        // OLA TTR due time (+ Progress)
        $tab[] = [
            'id' => '181',
            'table' => Item_Ola::getTable(),
            'field' => 'due_time',
            'datatype' => 'datetime',
            'name' => __('OLA') . ' ' . __('time to resolve') . ' - ' . __('due time + progress'),
            'massiveaction'      => false,
            'nosearch'           => true,
            'additionalfields' => ['TABLE.status', 'TABLE.date', 'olas_id', 'waiting_time', 'end_time'],
            'joinparams' => [
                'jointype'  => 'itemtype_item',
                'condition' => ['NEWTABLE.ola_type' => SLM::TTR,],
            ],
            'forcegroupby' => true,
        ];

        // OLA TTR exceeded
        $tab[] = [
            'id'                 => '182',
            'table'              => Item_Ola::getTable(),
            'field'              => 'is_late',
            'name'               => __('OLA') . ' ' . __('time to resolve exceeded'),
            'datatype'           => 'bool',
            'massiveaction'      => false,
            'computation'        => self::generateSLAOLAComputation('internal_time_to_resolve'),
            'joinparams' => [
                'jointype'  => 'itemtype_item',
                'condition' => ['NEWTABLE.ola_type' => SLM::TTR,],
            ],
            'forcegroupby'       => true,
            'usehaving' => true, // needed because of generateSLAOLAComputation() use a group function (max).
        ];

        // Ola levels
        $tab[] = [
            'id'                 => '192',
            'table'              => 'glpi_olalevels',
            'field'              => 'name',
            'name'               => __('OLA') . ' ' . _n('Escalation level', 'Escalation levels', 1),
            'massiveaction'      => false,
            'datatype'           => 'dropdown',
            'joinparams'         => [
                'beforejoin'         => [
                    'table'              => 'glpi_olalevels_tickets',
                    'joinparams'         => [
                        'jointype'           => 'child',
                    ],
                ],
            ],
            'forcegroupby'       => true,
        ];

        $validation_options = TicketValidation::rawSearchOptionsToAdd();
        if (
            !Session::haveRightsOr(
                TicketValidation::$rightname,
                [
                    TicketValidation::CREATEINCIDENT,
                    TicketValidation::CREATEREQUEST,
                ]
            )
        ) {
            foreach ($validation_options as &$validation_option) {
                if (isset($validation_option['table'])) {
                    $validation_option['massiveaction'] = false;
                }
            }
        }
        $tab = array_merge($tab, $validation_options);

        $tab = array_merge($tab, TicketSatisfaction::rawSearchOptionsToAdd());

        $tab = array_merge($tab, ITILFollowup::rawSearchOptionsToAdd());

        $tab = array_merge($tab, TicketTask::rawSearchOptionsToAdd());

        $tab = array_merge($tab, $this->getSearchOptionsStats());

        $tab[] = [
            'id'                 => '150',
            'table'              => $this->getTable(),
            'field'              => 'takeintoaccount_delay_stat',
            'name'               => __('Take into account time'),
            'datatype'           => 'timestamp',
            'forcegroupby'       => true,
            'massiveaction'      => false,
        ];

        if (
            Session::haveRightsOr(
                self::$rightname,
                [self::READALL, self::READASSIGN, self::OWN]
            )
        ) {
            $tab[] = [
                'id'                 => 'linktickets',
                'name'               => _n('Linked ticket', 'Linked tickets', Session::getPluralNumber()),
            ];

            $tab[] = [
                'id'                 => '40',
                'table'              => 'glpi_tickets_tickets',
                'field'              => 'tickets_id_1',
                'name'               => __('All linked tickets'),
                'massiveaction'      => false,
                'forcegroupby'       => true,
                'searchtype'         => 'equals',
                'joinparams'         => [
                    'jointype' => 'item_item',
                ],
                'additionalfields'   => ['tickets_id_2'],
            ];

            $tab[] = [
                'id'                 => '47',
                'table'              => 'glpi_tickets_tickets',
                'field'              => 'tickets_id_1',
                'name'               => __('Duplicated tickets'),
                'massiveaction'      => false,
                'searchtype'         => 'equals',
                'joinparams'         => [
                    'jointype'           => 'item_item',
                    'condition'          => ['NEWTABLE.link' => CommonITILObject_CommonITILObject::DUPLICATE_WITH],
                ],
                'additionalfields'   => ['tickets_id_2'],
                'forcegroupby'       => true,
            ];

            $tab[] = [
                'id'                 => '41',
                'table'              => 'glpi_tickets_tickets',
                'field'              => 'id',
                'name'               => __('Number of all linked tickets'),
                'massiveaction'      => false,
                'datatype'           => 'count',
                'usehaving'          => true,
                'joinparams'         => [
                    'jointype'           => 'item_item',
                ],
            ];

            $tab[] = [
                'id'                 => '46',
                'table'              => 'glpi_tickets_tickets',
                'field'              => 'id',
                'name'               => __('Number of duplicated tickets'),
                'massiveaction'      => false,
                'datatype'           => 'count',
                'usehaving'          => true,
                'joinparams'         => [
                    'jointype'           => 'item_item',
                    'condition'          => ['NEWTABLE.link' => CommonITILObject_CommonITILObject::DUPLICATE_WITH],
                ],
            ];

            $tab[] = [
                'id'                 => '50',
                'table'              => 'glpi_tickets',
                'field'              => 'id',
                'linkfield'          => 'tickets_id_2',
                'name'               => __('Parent tickets'),
                'massiveaction'      => false,
                'searchtype'         => 'equals',
                'datatype'           => 'itemlink',
                'usehaving'          => true,
                'joinparams'         => [
                    'beforejoin'         => [
                        'table'              => 'glpi_tickets_tickets',
                        'joinparams'         => [
                            'jointype'           => 'child',
                            'linkfield'          => 'tickets_id_1',
                            'condition'          => ['NEWTABLE.link' => CommonITILObject_CommonITILObject::SON_OF],
                        ],
                    ],
                ],
                'forcegroupby'       => true,
            ];

            $tab[] = [
                'id'                 => '67',
                'table'              => 'glpi_tickets',
                'field'              => 'id',
                'linkfield'          => 'tickets_id_1',
                'name'               => __('Child tickets'),
                'massiveaction'      => false,
                'searchtype'         => 'equals',
                'datatype'           => 'itemlink',
                'usehaving'          => true,
                'joinparams'         => [
                    'beforejoin'         => [
                        'table'              => 'glpi_tickets_tickets',
                        'joinparams'         => [
                            'jointype'           => 'child',
                            'linkfield'          => 'tickets_id_2',
                            'condition'          => ['NEWTABLE.link' => CommonITILObject_CommonITILObject::SON_OF],
                        ],
                    ],
                ],
                'forcegroupby'       => true,
            ];

            $tab[] = [
                'id'                 => '68',
                'table'              => 'glpi_tickets_tickets',
                'field'              => 'id',
                'name'               => __('Number of sons tickets'),
                'massiveaction'      => false,
                'datatype'           => 'count',
                'usehaving'          => true,
                'joinparams'         => [
                    'linkfield'          => 'tickets_id_2',
                    'jointype'           => 'child',
                    'condition'          => ['NEWTABLE.link' => CommonITILObject_CommonITILObject::SON_OF],
                ],
                'forcegroupby'       => true,
            ];

            $tab[] = [
                'id'                 => '69',
                'table'              => 'glpi_tickets_tickets',
                'field'              => 'id',
                'name'               => __('Number of parent tickets'),
                'massiveaction'      => false,
                'datatype'           => 'count',
                'usehaving'          => true,
                'joinparams'         => [
                    'linkfield'          => 'tickets_id_1',
                    'jointype'           => 'child',
                    'condition'          => ['NEWTABLE.link' => CommonITILObject_CommonITILObject::SON_OF],
                ],
                'additionalfields'   => ['tickets_id_2'],
            ];

            $tab = array_merge($tab, $this->getSearchOptionsSolution());

            if (Session::haveRight(TicketCost::$rightname, READ)) {
                $tab = array_merge($tab, TicketCost::rawSearchOptionsToAdd());
            }
        }

        if (Session::haveRight(Problem::$rightname, READ)) {
            $tab = array_merge(
                $tab,
                Problem::rawSearchOptionsToAdd(self::class)
            );
        }

        if (Session::haveRight(Change::$rightname, READ)) {
            $tab = array_merge($tab, Change::rawSearchOptionsToAdd(self::class));
        }

        $tab[] = [
            'id'                 => 'tools',
            'name'               => __('Tools'),
        ];

        $tab[] = [
            'id'                 => '193',
            'table'              => Contract::getTable(),
            'field'              => 'name',
            'linkfield'          => 'contracts_id',
            'name'               => Contract::getTypeName(1),
            'massiveaction'      => false,
            'searchtype'         => ['equals', 'contains'],
            'datatype'           => 'dropdown',
            'joinparams'         => [
                'beforejoin'         => [
                    'table'              => Ticket_Contract::getTable(),
                    'joinparams'         => [
                        'jointype'           => 'child',
                        'linkfield'          => 'tickets_id',
                    ],
                ],
            ],
        ];

        $tab[] = [
            'id'                 => '194',
            'table'              => ContractType::getTable(),
            'field'              => 'name',
            'linkfield'          => 'contracttypes_id',
            'name'               => ContractType::getTypeName(1),
            'massiveaction'      => false,
            'searchtype'         => ['equals', 'contains'],
            'datatype'           => 'dropdown',
            'joinparams'         => [
                'beforejoin'         => [
                    'table'              => Contract::getTable(),
                    'joinparams'         => [
                        'jointype'           => 'empty',
                        'linkfield'          => 'contracts_id',
                        'beforejoin'   => [
                            'table'        => Ticket_Contract::getTable(),
                            'joinparams'   => [
                                'jointype'   => 'child',
                                'linkfield'  => 'tickets_id',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        // Filter search fields for helpdesk
        if (
            !Session::isCron() // no filter for cron
            && (Session::getCurrentInterface() != 'central')
        ) {
            $tokeep = ['common', 'requester','satisfaction'];
            if (
                Session::haveRightsOr(
                    TicketValidation::$rightname,
                    array_merge(
                        TicketValidation::getValidateRights(),
                        TicketValidation::getCreateRights()
                    )
                )
            ) {
                $tokeep[] = 'validation';
            }
            $keep = false;
            foreach ($tab as $key => &$val) {
                if (!isset($val['table'])) {
                    $keep = in_array($val['id'], $tokeep);
                }
                if (!$keep) {
                    if (isset($val['table'])) {
                        $val['nosearch'] = true;
                    }
                }
            }
        }

        if (Session::haveRight(ProjectTask::$rightname, READ)) {
            $tab[] = [
                'id' => '111',
                'table' => ProjectTask::getTable(),
                'field' => 'name',
                'name' => ProjectTask::getTypeName(1),
                'datatype' => 'dropdown',
                'massiveaction' => false,
                'forcegroupby' => true,
                'joinparams' => [
                    'beforejoin' => [
                        'table' => ProjectTask_Ticket::getTable(),
                        'joinparams' => [
                            'jointype' => 'child',
                        ],
                    ],
                ],
            ];
        }

        return $tab;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {

        if (!is_array($values)) {
            $values = [$field => $values];
        }
        switch ($field) {
            case 'type':
                return htmlescape(self::getTicketTypeName($values[$field]));
            case '_virtual_age':
                $calendars_id = Entity::getUsedConfig('id', $values['entities_id'], 'calendars_id', 0);

                if ($calendars_id) {
                    $calendar = new Calendar();
                    $calendar->getFromDB($calendars_id);
                    $time = $calendar->getActiveTimeBetween($values['date'], Session::getCurrentTime());
                } else {
                    $ticket_date = new DateTime($values['date']);
                    $now = new DateTime(Session::getCurrentTime());
                    $time = $now->getTimestamp() - $ticket_date->getTimestamp();
                }

                return htmlescape(sprintf(__('%s hours %s minutes'), floor($time / 3600), floor(($time % 3600) / 60)));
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
                return self::dropdownType($name, $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /**
     * Dropdown of ticket type
     *
     * @param string $name     Select name
     * @param array  $options  Array of options:
     *    - value     : integer / preselected value (default 0)
     *    - toadd     : array / array of specific values to add at the beginning
     *    - display   : boolean / display or get string (default true)
     *
     * @return string id of the select
     **/
    public static function dropdownType($name, $options = [])
    {

        $params = [
            'value'     => 0,
            'toadd'     => [],
            'on_change' => '',
            'display'   => true,
        ];

        if (is_array($options) && count($options)) {
            foreach ($options as $key => $val) {
                $params[$key] = $val;
            }
        }

        $items = [];
        if (count($params['toadd']) > 0) {
            $items = $params['toadd'];
        }

        $items += self::getTypes();

        return Dropdown::showFromArray($name, $items, $params);
    }


    /**
     * Get ticket types
     *
     * @return array Array of types
     **/
    public static function getTypes()
    {

        $options = [
            self::INCIDENT_TYPE => __('Incident'),
            self::DEMAND_TYPE   => __('Request'),
        ];

        return $options;
    }


    /**
     * Get ticket type Name
     *
     * @param int $value Type ID
     *
     * @return string|int
     */
    public static function getTicketTypeName($value)
    {

        switch ($value) {
            case self::INCIDENT_TYPE:
                return __('Incident');

            case self::DEMAND_TYPE:
                return __('Request');

            default:
                // Return $value if not defined
                return $value;
        }
    }

    public static function getAllStatusArray($withmetaforsearch = false)
    {
        $tab = [
            self::INCOMING => _x('status', 'New'),
            self::APPROVAL => _n('Approval', 'Approvals', 1),
            self::ASSIGNED => _x('status', 'Processing (assigned)'),
            self::PLANNED  => _x('status', 'Processing (planned)'),
            self::WAITING  => __('Pending'),
            self::SOLVED   => _x('status', 'Solved'),
            self::CLOSED   => _x('status', 'Closed'),
        ];

        if ($withmetaforsearch) {
            $tab['notold']    = _x('status', 'Not solved');
            $tab['notclosed'] = _x('status', 'Not closed');
            $tab['process']   = __('Processing');
            $tab['old']       = _x('status', 'Solved + Closed');
            $tab['all']       = __('All');
        }

        return $tab;
    }


    /**
     * Get the ITIL object closed status list
     *
     * @since 0.83
     *
     * @return array
     **/
    public static function getClosedStatusArray()
    {
        return [self::CLOSED];
    }


    /**
     * Get the ITIL object solved status list
     *
     * @since 0.83
     *
     * @return array
     **/
    public static function getSolvedStatusArray()
    {
        return [self::SOLVED];
    }

    /**
     * Get the ITIL object new status list
     *
     * @since 0.83.8
     *
     * @return array
     **/
    public static function getNewStatusArray()
    {
        return [self::INCOMING];
    }

    /**
     * Get the ITIL object assign or plan status list
     *
     * @since 0.83
     *
     * @return array
     **/
    public static function getProcessStatusArray()
    {
        return [self::ASSIGNED, self::PLANNED];
    }


    /**
     * Calculate Ticket TCO for an item
     *
     *@param CommonDBTM $item  Object of the item
     *
     *@return float
     **/
    public static function computeTco(CommonDBTM $item)
    {
        global $DB;

        $totalcost = 0;

        $iterator = $DB->request([
            'SELECT'    => 'glpi_ticketcosts.*',
            'FROM'      => 'glpi_ticketcosts',
            'LEFT JOIN' => [
                'glpi_items_tickets' => [
                    'ON' => [
                        'glpi_items_tickets' => 'tickets_id',
                        'glpi_ticketcosts'   => 'tickets_id',
                    ],
                ],
            ],
            'WHERE'     => [
                'glpi_items_tickets.itemtype' => get_class($item),
                'glpi_items_tickets.items_id' => $item->getID(),
                'OR'                          => [
                    'glpi_ticketcosts.cost_time'     => ['>', 0],
                    'glpi_ticketcosts.cost_fixed'    => ['>', 0],
                    'glpi_ticketcosts.cost_material' => ['>', 0],
                ],
            ],
        ]);

        foreach ($iterator as $data) {
            $totalcost += TicketCost::computeTotalCost(
                $data["actiontime"],
                $data["cost_time"],
                $data["cost_fixed"],
                $data["cost_material"]
            );
        }
        return $totalcost;
    }

    public static function getDefaultValues($entity = 0)
    {
        global $CFG_GLPI;

        if (is_numeric(Session::getLoginUserID(false))) {
            $users_id_requester = Session::getLoginUserID();
            $users_id_assign    = Session::getLoginUserID();
            $requester_notification_enable = $_SESSION['glpiis_notif_enable_default'];
            $assignee_notification_enable  = $_SESSION['glpiis_notif_enable_default'];

            // No default requester if own ticket right = tech and update_ticket right to update requester
            if (Session::haveRightsOr(self::$rightname, [UPDATE, self::OWN]) && !$_SESSION['glpiset_default_requester']) {
                $users_id_requester = 0;
                $requester_notification_enable = 1; // no default requester reset to true
            }
            if (!Session::haveRight(self::$rightname, self::OWN) || !$_SESSION['glpiset_default_tech']) {
                $users_id_assign = 0;
                $assignee_notification_enable = 1; // no default assign reset to true
            }
            $entity      = Session::getActiveEntity();
            $requesttype = $_SESSION['glpidefault_requesttypes_id'];
        } else {
            $requester_notification_enable = 1;
            $assignee_notification_enable = 1;
            $users_id_requester = 0;
            $users_id_assign    = 0;
            $requesttype        = $CFG_GLPI['default_requesttypes_id'];
        }

        $type = Entity::getUsedConfig('tickettype', $entity, '', Ticket::INCIDENT_TYPE);

        $default_use_notif = Entity::getUsedConfig('is_notif_enable_default', $entity, '', 1);

        // Set default values...
        return  ['_users_id_requester'       => $users_id_requester,
            '_users_id_requester_notif' => ['use_notification'  => [(string) ($default_use_notif & $requester_notification_enable)],
                'alternative_email' => [''],
            ],
            '_groups_id_requester'      => 0,
            '_users_id_assign'          =>  $users_id_assign,
            '_users_id_assign_notif'    => ['use_notification'  => [(string) ($default_use_notif & $assignee_notification_enable)],
                'alternative_email' => [''],
            ],
            '_groups_id_assign'         => 0,
            '_users_id_observer'        => 0,
            '_users_id_observer_notif'  => ['use_notification'  => [$default_use_notif],
                'alternative_email' => [''],
            ],
            '_groups_id_observer'       => 0,
            '_link'                     => [
                'itemtype_1' => Ticket::class,
                'items_id_1' => 0,
                'link'       => '',
            ],
            '_suppliers_id_assign'      => 0,
            '_suppliers_id_assign_notif' => ['use_notification'  => [$default_use_notif],
                'alternative_email' => [''],
            ],
            'name'                      => '',
            'content'                   => '',
            'itilcategories_id'         => 0,
            'urgency'                   => Urgency::MEDIUM->value,
            'impact'                    => 3,
            'priority'                  => self::computePriority(3, 3),
            'requesttypes_id'           => $requesttype,
            'actiontime'                => 0,
            'date'                      => 'NULL',
            'entities_id'               => $entity,
            'status'                    => self::INCOMING,
            'followup'                  => [],
            'itemtype'                  => '',
            'items_id'                  => 0,
            'locations_id'              => 0,
            'plan'                      => [],
            'time_to_resolve'           => 'NULL',
            'time_to_own'               => 'NULL',
            'slas_id_tto'               => 0,
            'slas_id_ttr'               => 0,
            '_olas_id'                  => [],
            '_olas_id_ttr'              => [], // needed to handle field in Ticket::setPredefinedFields(), no other uses
            '_olas_id_tto'              => [], // needed to handle field in Ticket::setPredefinedFields(), no other uses
            '_add_validation'           => 0,
            '_validation_targets'       => [],
            'type'                      => $type,
            '_documents_id'             => [],
            '_tasktemplates_id'         => [],
            '_content'                  => [],
            '_tag_content'              => [],
            '_filename'                 => [],
            '_tag_filename'             => [],
            '_actors'                   => [],
            '_contracts_id'             => 0,
            'externalid'                => '',
            'slastatuses_id'            => 0,
        ];
    }


    /**
     * Check if the category is valid for the given type and entity.
     *
     * @param array $input An associative array containing 'itilcategories_id', 'type', and 'entities_id'.
     *
     * @return bool
     */
    public static function isCategoryValid(array $input): bool
    {
        $cat = new ITILCategory();
        if ($cat->getFromDB($input['itilcategories_id'])) {
            switch ($input['type']) {
                case self::INCIDENT_TYPE:
                    if (!$cat->fields['is_incident']) {
                        return false;
                    }
                    break;

                case self::DEMAND_TYPE:
                    if (!$cat->fields['is_request']) {
                        return false;
                    }
                    break;

                default:
                    break;
            }
            // Check category / entity validity
            if (
                $cat->fields['entities_id'] != $input['entities_id']
                && !(
                    $cat->isRecursive()
                    && in_array($input['entities_id'], getSonsOf('glpi_entities', $cat->fields['entities_id']))
                )
            ) {
                return false;
            }
        }
        return true;
    }


    public function showForm($ID, array $options = [])
    {
        // show full create form only to tech users
        if ($ID <= 0 && Session::getCurrentInterface() !== "central") {
            return false;
        }

        $entities_id = $this->getEntitiesIdFromAddFromItemOptions($options);
        if ($entities_id !== null) {
            $options['entities_id'] = $entities_id;
        }

        $this->restoreInputAndDefaults($ID, $options, null, true);

        if (!isset($options['_skip_promoted_fields'])) {
            $options['_skip_promoted_fields'] = false;
        }

        if (static::isNewID($ID)) {
            // Override some values only for the initial load of a new ticket
            // Override default values from projecttask if needed
            if (isset($options['_projecttasks_id'])) {
                $pt = new ProjectTask();
                if ($pt->getFromDB($options['_projecttasks_id'])) {
                    $options['name'] = $pt->fields['name'];
                    $options['content'] = $pt->fields['content'];
                    $options['entities_id'] = $pt->fields['entities_id'];
                }
            }
            // Override default values from followup if needed
            if (isset($options['_promoted_fup_id']) && !$options['_skip_promoted_fields']) {
                $fup = new ITILFollowup();
                if ($fup->getFromDB($options['_promoted_fup_id'])) {
                    $options['content'] = $fup->fields['content'];
                    $options['_users_id_requester'] = $fup->fields['users_id'];
                    // FIXME Use new format
                    $options['_link'] = [
                        'link'         => CommonITILObject_CommonITILObject::SON_OF,
                        'tickets_id_2' => $fup->fields['items_id'],
                    ];

                    // Set entity from parent
                    $parent_itemtype = $fup->fields['itemtype'];
                    $parent = getItemForItemtype($parent_itemtype);
                    if ($parent->getFromDB($fup->fields['items_id'])) {
                        $options['entities_id'] = $parent->fields['entities_id'];
                    }
                }
                //Allow overriding the default values
                $options['_skip_promoted_fields'] = true;
            }
            // Override default values from task if needed
            if (isset($options['_promoted_task_id']) && !$options['_skip_promoted_fields']) {
                $tickettask = new TicketTask();
                if ($tickettask->getFromDB($options['_promoted_task_id'])) {
                    $options['content'] = $tickettask->fields['content'];
                    $options['_users_id_requester'] = $tickettask->fields['users_id'];
                    $options['_users_id_assign'] = $tickettask->fields['users_id_tech'];
                    $options['_groups_id_assign'] = $tickettask->fields['groups_id_tech'];
                    // FIXME Use new format
                    $options['_link'] = [
                        'link'         => CommonITILObject_CommonITILObject::SON_OF,
                        'tickets_id_2' => $tickettask->fields['tickets_id'],
                    ];

                    // Set entity from parent
                    $parent = new Ticket();
                    if ($parent->getFromDB($tickettask->fields['tickets_id'])) {
                        $options['entities_id'] = $parent->fields['entities_id'];
                    }
                }
                //Allow overriding the default values
                $options['_skip_promoted_fields'] = true;
            }
            $options['_olas_id'] = []; // $this->setPredefinedFields() needs it
        }

        // Default check
        if ($ID > 0) {
            $this->check($ID, READ);
        } else {
            // Create item
            $this->check(-1, CREATE, $options);
        }

        $userentities = [];
        if (!$ID) {
            $userentities = $this->getEntitiesForRequesters($options);

            if (
                count($userentities) > 0
                && !in_array($this->fields["entities_id"], $userentities)
            ) {
                // If entity is not in the list of user's entities,
                // then use as default value the first value of the user's entities list
                $first_entity = current($userentities);
                $this->fields["entities_id"] = $first_entity;
                // Pass to values
                $options['entities_id']      = $first_entity;
            }
        }

        // Check category / type validity
        if (
            $options['itilcategories_id']
            && !$this::isCategoryValid($options)
        ) {
            $options['itilcategories_id'] = 0;
            $this->fields['itilcategories_id'] = 0;
        }

        if ($options['type'] <= 0) {
            $options['type'] = Entity::getUsedConfig(
                'tickettype',
                $options['entities_id'],
                '',
                Ticket::INCIDENT_TYPE
            );
        }

        if (!isset($options['_promoted_fup_id'])) {
            $options['_promoted_fup_id'] = 0;
        }

        if (!isset($options['_promoted_task_id'])) {
            $options['_promoted_task_id'] = 0;
        }

        // Load template if available :
        $predefined_template = 0;
        $template_class = static::getTemplateClass();
        if (class_exists($template_class) && (int) $ID > 0 && isset($this->fields[$template_class::getForeignKeyField()])) {
            $predefined_template = $this->fields[$template_class::getForeignKeyField()];
        }
        $tt = $this->getITILTemplateToUse(
            $options['template_preview'] ?? $predefined_template,
            $this->fields['type'],
            ($ID ? $this->fields['itilcategories_id'] : $options['itilcategories_id']),
            ($ID ? $this->fields['entities_id'] : $options['entities_id'])
        );

        // override current fields in options with template fields and return the array of these predefined fields
        $this->fields['_olas_id'] = array_column($this->getOlasData(), 'olas_id');
        $predefined_fields = $this->setPredefinedFields($tt, $options, self::getDefaultValues());

        // check right used for this ticket
        $canupdate     = !$ID
                        || (Session::getCurrentInterface() == "central"
                            && $this->can($this->getID(), UPDATE));
        $can_requester = $this->canRequesterUpdateItem();
        $canpriority   = (bool) Session::haveRight(self::$rightname, self::CHANGEPRIORITY);
        $canassign     = $this->canAssign();
        $canassigntome = $this->canAssignToMe();
        $cancreateuser = (bool) User::canCreate();

        if ($cancreateuser) {
            echo Ajax::createIframeModalWindow('add_' . $ID, User::getFormURL(), [
                'display' => false,
                'extradata' => [
                    'entities_id' => $this->fields['entities_id'],
                    'simplified_form' => 1,
                ],
            ]);
        }

        if ($ID && in_array($this->fields['status'], static::getClosedStatusArray())) {
            $canupdate = false;
            // No update for actors
            $options['_noupdate'] = true;
            $canpriority = false;
        }

        $ttr_sla = new SLA();
        $ttr_sla->getFromDB($this->fields['slas_id_ttr']);

        $tto_sla = new SLA();
        $tto_sla->getFromDB($this->fields['slas_id_tto']);

        if ($this->isNewItem()) {
            $options['_canupdate'] = Session::haveRight(Ticket::$rightname, CREATE);
        } else {
            $options['_canupdate'] = Session::haveRight(Ticket::$rightname, UPDATE);
        }

        // If a link is specified in the old format, convert it to the new one
        if (isset($options['_link']) && isset($options['_link']['tickets_id_2'])) {
            $options['_link'] = [
                'itemtype_1' => self::class,
                'itemtype_2' => self::class,
                'items_id_2' => $options['_link']['tickets_id_2'],
            ];
        }

        $item_ticket = null;
        if ($options['_canupdate']) {
            $item_ticket = new Item_Ticket();
        }

        $mention_options = UserMention::getMentionOptions($this);

        TemplateRenderer::getInstance()->display('components/itilobject/layout.html.twig', [
            'item'                      => $this,
            'mention_options'           => $mention_options,
            'timeline_itemtypes'        => $this->getTimelineItemtypes(),
            'legacy_timeline_actions'   => $this->getLegacyTimelineActionsHTML(),
            'params'                    => $options,
            'entities_id'               => $ID ? $this->fields['entities_id'] : $options['entities_id'],
            'timeline'                  => $this->getTimelineItems(),
            'itiltemplate_key'          => self::getTemplateFormFieldName(),
            'itiltemplate'              => $tt,
            'predefined_fields'         => Toolbox::prepareArrayForInput($predefined_fields),
            'item_commonitilobject'     => $item_ticket,
            'ttr_sla'                   => $ttr_sla,
            'tto_sla'                   => $tto_sla,
            'canupdate'                 => $canupdate,
            'can_requester'             => $can_requester,
            'canpriority'               => $canpriority,
            'canassign'                 => $canassign,
            'canassigntome'             => $canassigntome,
            'userentities'              => $userentities,
            'cancreateuser'             => $cancreateuser,
            'canreadnote'               => Session::haveRight(Entity::$rightname, READNOTE),
            'has_pending_reason'        => PendingReason_Item::getForItem($this) !== false,
            'show_tickets_properties_on_helpdesk' => Entity::getUsedConfig(
                'show_tickets_properties_on_helpdesk',
                Session::getActiveEntity(),
            ),
            'survey'                    => $this->getSatisfactionSurvey(),
        ]);

        return true;
    }

    /**
     * @param int $start
     * @param string  $status             (default ''process)
     * @param bool $showgrouptickets   (true by default)
     * @param bool $display            set to false to return html
     *
     * @return void|string|false
     */
    public static function showCentralList($start, $status = "process", bool $showgrouptickets = true, bool $display = true)
    {
        global $DB;

        $ticket_validation_rights = Session::haveRightsOr(TicketValidation::$rightname, TicketValidation::getValidateRights());

        if (!Session::haveRightsOr(self::$rightname, [self::READALL, self::READASSIGN, self::READGROUP, self::READMY]) && !$ticket_validation_rights) {
            return false;
        }

        $search_users_id = [new QueryExpression('false')];
        $search_assign = [new QueryExpression('false')];
        $search_observer = [new QueryExpression('false')];
        $SELECT = ['glpi_tickets.id', 'glpi_tickets.date_mod'];
        $JOINS = [];
        $WHERE = [
            'glpi_tickets.is_deleted' => 0,
        ];

        $table = $showgrouptickets ? Group_Ticket::getTable() : Ticket_User::getTable();
        $reject_assign_user = [];
        $reject_requester_or_assign_user = [];

        if ($showgrouptickets) {
            if (count($_SESSION['glpigroups'])) {
                $reject_assign_user = [
                    $table . '.groups_id' => $_SESSION['glpigroups'],
                    $table . '.type'      => CommonITILActor::ASSIGN,
                ];
                $reject_requester_or_assign_user = [
                    $table . '.groups_id' => $_SESSION['glpigroups'],
                    $table . '.type'      => [CommonITILActor::ASSIGN, CommonITILActor::REQUESTER],
                ];
                if (Session::haveRightsOr(self::$rightname, [self::READALL, self::READASSIGN])) {
                    $search_assign = [
                        $table . '.groups_id'  => $_SESSION['glpigroups'],
                        $table . '.type'       => CommonITILActor::ASSIGN,
                    ];
                }

                if (Session::haveRightsOr(self::$rightname, [self::READALL, self::READGROUP])) {
                    $search_users_id = [
                        $table . '.groups_id' => $_SESSION['glpigroups'],
                        $table . '.type'      => CommonITILActor::REQUESTER,
                    ];
                    $search_observer = [
                        $table . '.groups_id' => $_SESSION['glpigroups'],
                        $table . '.type'      => CommonITILActor::OBSERVER,
                    ];
                }
            }
        } else {
            $reject_assign_user = [
                $table . '.users_id' => Session::getLoginUserID(),
                $table . '.type'     => CommonITILActor::ASSIGN,
            ];
            $reject_requester_or_assign_user = [
                $table . '.users_id' => Session::getLoginUserID(),
                $table . '.type'     => [CommonITILActor::ASSIGN, CommonITILActor::REQUESTER],
            ];
            if (Session::haveRightsOr(self::$rightname, [self::READALL, self::READMY]) || $ticket_validation_rights) {
                $search_users_id = [
                    $table . '.users_id' => Session::getLoginUserID(),
                    $table . '.type'     => CommonITILActor::REQUESTER,
                ];
                $search_observer = [
                    $table . '.users_id' => Session::getLoginUserID(),
                    $table . '.type'     => CommonITILActor::OBSERVER,
                ];
            }
            if (Session::haveRightsOr(self::$rightname, [self::READALL, self::READASSIGN]) || $ticket_validation_rights) {
                $search_assign = [
                    $table . '.users_id' => Session::getLoginUserID(),
                    $table . '.type'     => CommonITILActor::ASSIGN,
                ];
            }
        }

        switch ($status) {
            case "waiting": // waiting tickets
                $WHERE = array_merge(
                    $WHERE,
                    $search_assign,
                    ['glpi_tickets.status' => self::WAITING]
                );
                break;

            case "process": // planned or assigned or incoming tickets
                $WHERE = array_merge(
                    $WHERE,
                    $search_assign,
                    ['glpi_tickets.status' => array_merge(self::getProcessStatusArray(), [self::INCOMING])]
                );

                break;

            case "toapprove": //tickets waiting for approval
                $ORWHERE = ['AND' => $search_users_id];
                if (!$showgrouptickets &&  Session::haveRight(Ticket::$rightname, Ticket::SURVEY)) {
                    $ORWHERE[] = ['glpi_tickets.users_id_recipient' => Session::getLoginUserID()];
                }
                $WHERE[] = ['OR' => $ORWHERE];
                $WHERE['glpi_tickets.status'] = self::SOLVED;
                break;

            case "tovalidate": // tickets waiting for validation
                $JOINS['LEFT JOIN'] = [
                    'glpi_ticketvalidations' => [
                        'ON' => [
                            'glpi_ticketvalidations'   => 'tickets_id',
                            'glpi_tickets'             => 'id',
                        ],
                    ],
                ];
                $WHERE = array_merge(
                    $WHERE,
                    [
                        TicketValidation::getTargetCriteriaForUser(Session::getLoginUserID()),
                        'glpi_ticketvalidations.status'  => CommonITILValidation::WAITING,
                        'glpi_tickets.global_validation' => CommonITILValidation::WAITING,
                        'NOT'                            => [
                            'glpi_tickets.status'   => [self::SOLVED, self::CLOSED],
                        ],
                    ]
                );
                break;

            case "validation.rejected": // tickets with rejected validation (approval)
            case "rejected": //old ambiguous key
                $WHERE = array_merge(
                    $WHERE,
                    $search_assign,
                    [
                        'glpi_tickets.status'            => ['<>', self::CLOSED],
                        'glpi_tickets.global_validation' => CommonITILValidation::REFUSED,
                    ]
                );
                break;

            case "solution.rejected": // tickets with rejected solution
                $subq = new QuerySubQuery([
                    'SELECT' => 'last_solution.id',
                    'FROM'   => 'glpi_itilsolutions AS last_solution',
                    'WHERE'  => [
                        'last_solution.items_id'   => new QueryIdentifier('glpi_tickets.id'),
                        'last_solution.itemtype'   => self::class,
                    ],
                    'ORDER'  => ['last_solution.date_creation DESC', 'last_solution.id DESC'],
                    'LIMIT'  => 1,
                ]);

                $JOINS['LEFT JOIN'] = [
                    'glpi_itilsolutions' => [
                        'ON' => [
                            'glpi_itilsolutions' => 'id',
                            $subq,
                        ],
                    ],
                ];

                $WHERE = array_merge(
                    $WHERE,
                    $search_assign,
                    [
                        'glpi_tickets.status'         => ['<>', self::CLOSED],
                        'glpi_itilsolutions.status'   => CommonITILValidation::REFUSED,
                    ]
                );
                break;
            case "observed":
                $WHERE = array_merge(
                    $WHERE,
                    $search_observer,
                    [
                        Ticket::getTable() . '.status'   => [
                            self::INCOMING,
                            self::PLANNED,
                            self::ASSIGNED,
                            self::WAITING,
                        ],
                    ],
                    [
                        Ticket::getTable() . '.id' => [
                            'NOT IN',
                            new QuerySubQuery([
                                'SELECT' => $table . '.tickets_id',
                                'FROM'   => $table,
                                'WHERE'  => $reject_requester_or_assign_user,
                            ]),
                        ],
                    ]
                );
                break;

            case "survey": // tickets for which the satisfaction survey has not been completed and is still valid
                $SELECT[] = 'glpi_tickets.entities_id';
                $SELECT[] = 'glpi_entities.inquest_config';
                $SELECT[] = 'glpi_ticketsatisfactions.date_begin';
                $JOINS['INNER JOIN'] = [
                    'glpi_ticketsatisfactions' => [
                        'ON' => [
                            'glpi_ticketsatisfactions' => 'tickets_id',
                            'glpi_tickets'             => 'id',
                        ],
                    ],
                    'glpi_entities'            => [
                        'ON' => [
                            'glpi_tickets'    => 'entities_id',
                            'glpi_entities'   => 'id',
                        ],
                    ],
                ];
                $ORWHERE = ['AND' => $search_users_id];
                if (!$showgrouptickets &&  Session::haveRight(Ticket::$rightname, Ticket::SURVEY)) {
                    $ORWHERE[] = ['glpi_tickets.users_id_recipient' => Session::getLoginUserID()];
                }
                $WHERE[] = ['OR' => $ORWHERE];

                $WHERE = array_merge(
                    $WHERE,
                    [
                        'glpi_tickets.status'   => self::CLOSED,
                        // We can ignore any tickets closed more than Entity::MAX_INQUEST_DURATION_DAYS days ago as no survey is valid after that
                        new QueryExpression(
                            QueryFunction::dateDiff(
                                expression1: QueryFunction::curDate(),
                                expression2: 'glpi_tickets.closedate'
                            ) . ' <= ' . Entity::MAX_INQUEST_DURATION_DAYS
                        ),
                        [
                            'OR' => [
                                [
                                    'glpi_tickets.entities_id' => ['<>', 0], // Root entity never inherits
                                    'glpi_entities.inquest_config' => Entity::CONFIG_PARENT, // We need to resolve the inquest_duration in PHP
                                ],
                                'glpi_entities.inquest_duration' => 0,
                                new QueryExpression(
                                    QueryFunction::dateDiff(
                                        expression1: QueryFunction::dateAdd(
                                            date: new QueryIdentifier('glpi_ticketsatisfactions.date_begin'),
                                            interval: new QueryIdentifier('glpi_entities.inquest_duration'),
                                            interval_unit: 'DAY'
                                        ),
                                        expression2: QueryFunction::curDate()
                                    ) . ' > 0'
                                ),
                            ],
                        ],
                        'glpi_ticketsatisfactions.date_answered'  => null,
                    ]
                );
                break;

            case "requestbyself": // on affiche les tickets demand??s le user qui sont planifi??s ou assign??s
                // ?? quelqu'un d'autre (exclut les self-tickets)

            default:
                $WHERE = array_merge(
                    $WHERE,
                    $search_users_id,
                    [
                        Ticket::getTable() . '.status'   => [
                            self::INCOMING,
                            self::PLANNED,
                            self::ASSIGNED,
                            self::WAITING,
                        ],
                    ],
                    [
                        Ticket::getTable() . '.id' => [
                            'NOT IN',
                            new QuerySubQuery([
                                'SELECT' => $table . '.tickets_id',
                                'FROM'   => $table,
                                'WHERE'  => $reject_assign_user,
                            ]),
                        ],
                    ]
                );
        }

        $criteria = [
            'SELECT'          => $SELECT,
            'DISTINCT'        => true,
            'FROM'            => 'glpi_tickets',
            'LEFT JOIN'       => [
                'glpi_tickets_users'    => [
                    'ON' => [
                        'glpi_tickets_users' => 'tickets_id',
                        'glpi_tickets'       => 'id',
                    ],
                ],
                'glpi_groups_tickets'   => [
                    'ON' => [
                        'glpi_groups_tickets'   => 'tickets_id',
                        'glpi_tickets'          => 'id',
                    ],
                ],
            ],
            'WHERE'           => $WHERE + getEntitiesRestrictCriteria('glpi_tickets'),
            'ORDERBY'         => 'glpi_tickets.date_mod DESC',
        ];
        if (count($JOINS)) {
            $criteria = array_merge_recursive($criteria, $JOINS);
        }

        $results = iterator_to_array($DB->request($criteria), false);

        if ($status === 'survey') {
            $duration_cache = [];
            // Evaluate the resolved inquest_duration for any results with inquest_config = Entity::CONFIG_PARENT
            foreach ($results as $k => $result) {
                if ($result['inquest_config'] !== Entity::CONFIG_PARENT) {
                    // No need to evaluate the duration for this result
                    continue;
                }
                $entities_id = $result['entities_id'];
                if (!isset($duration_cache[$entities_id])) {
                    $duration_cache[$entities_id] = Entity::getUsedConfig('inquest_config', $entities_id, 'inquest_duration');
                }

                // Is the survey still valid?
                $is_valid = $duration_cache[$entities_id] === 0
                    || (strtotime($result['date_begin']) + $duration_cache[$entities_id] * DAY_TIMESTAMP) > strtotime(Session::getCurrentTime());
                if (!$is_valid) {
                    // Remove the result from the list
                    unset($results[$k]);
                }
            }
        }

        $total_row_count = count($results);
        $displayed_row_count = min((int) $_SESSION['glpidisplay_count_on_home'], $total_row_count);

        if ($total_row_count > 0) {
            $options  = [
                'criteria' => [],
                'reset'    => 'reset',
            ];
            $forcetab = '';
            if ($showgrouptickets) {
                switch ($status) {
                    case "toapprove":
                        $options['criteria'][0]['field']      = 12; // status
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = self::SOLVED;
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['field']      = 71; // groups_id
                        $options['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['value']      = 'mygroups';
                        $options['criteria'][1]['link']       = 'AND';
                        $forcetab                 = 'Ticket$2';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Your tickets to close'), $displayed_row_count, $total_row_count) . "</a>";
                        break;

                    case "waiting":
                        $options['criteria'][0]['field']      = 12; // status
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = self::WAITING;
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['field']      = 8; // groups_id_assign
                        $options['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['value']      = 'mygroups';
                        $options['criteria'][1]['link']       = 'AND';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options, '&')) . "\">"
                            . Html::makeTitle(__('Tickets on pending status'), $displayed_row_count, $total_row_count) . "</a>";
                        break;

                    case "process":
                        $options['criteria'] = [
                            [
                                'field'        => 8,
                                'searchtype'   => 'equals',
                                'value'        => 'mygroups',
                                'link'         => 'AND',
                            ],
                            [
                                'link' => 'AND',
                                'criteria' => [
                                    [
                                        'link'        => 'AND',
                                        'field'       => 12,
                                        'searchtype'  => 'equals',
                                        'value'       => Ticket::INCOMING,
                                    ],
                                    [
                                        'link'        => 'OR',
                                        'field'       => 12,
                                        'searchtype'  => 'equals',
                                        'value'       => 'process',
                                    ],
                                ],
                            ],
                        ];

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Tickets to be processed'), $displayed_row_count, $total_row_count) . "</a>";
                        break;

                    case "observed":
                        $options['criteria'][0]['field']      = 12; // status
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = 'notold';
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['field']      = 65; // groups_id
                        $options['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['value']      = 'mygroups';
                        $options['criteria'][1]['link']       = 'AND';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Your observed tickets'), $displayed_row_count, $total_row_count) . "</a>";
                        break;

                    case "requestbyself":
                    default:
                        $options['criteria'][0]['field']      = 12; // status
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = 'notold';
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['field']      = 71; // groups_id
                        $options['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['value']      = 'mygroups';
                        $options['criteria'][1]['link']       = 'AND';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Your tickets in progress'), $displayed_row_count, $total_row_count) . "</a>";
                }
            } else {
                switch ($status) {
                    case "waiting":
                        $options['criteria'][0]['field']      = 12; // status
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = self::WAITING;
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['field']      = 5; // users_id_assign
                        $options['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['value']      = Session::getLoginUserID();
                        $options['criteria'][1]['link']       = 'AND';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Tickets on pending status'), $displayed_row_count, $total_row_count) . "</a>";
                        break;

                    case "process":
                        $options['criteria'] = [
                            [
                                'field'        => 5,
                                'searchtype'   => 'equals',
                                'value'        => 'myself',
                                'link'         => 'AND',
                            ],
                            [
                                'link' => 'AND',
                                'criteria' => [
                                    [
                                        'link'        => 'AND',
                                        'field'       => 12,
                                        'searchtype'  => 'equals',
                                        'value'       => Ticket::INCOMING,
                                    ],
                                    [
                                        'link'        => 'OR',
                                        'field'       => 12,
                                        'searchtype'  => 'equals',
                                        'value'       => 'process',
                                    ],
                                ],
                            ],
                        ];

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Tickets to be processed'), $displayed_row_count, $total_row_count) . "</a>";
                        break;

                    case "tovalidate":
                        $options['criteria'][0]['field']      = 55; // validation status
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = CommonITILValidation::WAITING;
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['criteria'][0]['field']      = 59; // validation aprobator user
                        $options['criteria'][1]['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][1]['criteria'][0]['value']      = 'myself'; // Resolved as current user's ID
                        $options['criteria'][1]['criteria'][1]['field']      = 195; // validation aprobator substitute user
                        $options['criteria'][1]['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['criteria'][1]['value']      = 'myself'; // Resolved as current user's ID
                        $options['criteria'][1]['criteria'][1]['link']       = 'OR';
                        $options['criteria'][1]['criteria'][2]['field']      = 196; // validation aprobator group
                        $options['criteria'][1]['criteria'][2]['searchtype'] = 'equals';
                        $options['criteria'][1]['criteria'][2]['value']      = 'mygroups'; // Resolved as groups the current user belongs to
                        $options['criteria'][1]['criteria'][2]['link']       = 'OR';
                        $options['criteria'][1]['criteria'][3]['field']      = 197; // validation aprobator group
                        $options['criteria'][1]['criteria'][3]['searchtype'] = 'equals';
                        $options['criteria'][1]['criteria'][3]['value']      = 'myself'; // Resolved as groups the current user belongs to
                        $options['criteria'][1]['criteria'][3]['link']       = 'OR';
                        $options['criteria'][1]['link']       = 'AND';

                        $options['criteria'][2]['field']      = 12; // validation aprobator
                        $options['criteria'][2]['searchtype'] = 'equals';
                        $options['criteria'][2]['value']      = 'notold';
                        $options['criteria'][2]['link']       = 'AND';

                        $options['criteria'][3]['field']      = 52; // global validation status
                        $options['criteria'][3]['searchtype'] = 'equals';
                        $options['criteria'][3]['value']      = CommonITILValidation::WAITING;
                        $options['criteria'][3]['link']       = 'AND';
                        $forcetab                             = 'Ticket$main';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Your tickets to approve'), $displayed_row_count, $total_row_count) . "</a>";

                        break;

                    case "validation.rejected":
                    case "rejected": // old ambiguous key
                        $options['criteria'][0]['field']      = 52; // validation status
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = CommonITILValidation::REFUSED;
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['field']      = 5; // assign user
                        $options['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['value']      = Session::getLoginUserID();
                        $options['criteria'][1]['link']       = 'AND';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Your tickets having rejected approval status'), $displayed_row_count, $total_row_count) . "</a>";

                        break;

                    case "solution.rejected":
                        $options['criteria'][0]['field']      = 39; // last solution status
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = CommonITILValidation::REFUSED;
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['field']      = 5; // assign user
                        $options['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['value']      = Session::getLoginUserID();
                        $options['criteria'][1]['link']       = 'AND';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Your tickets having rejected solution'), $displayed_row_count, $total_row_count) . "</a>";

                        break;

                    case "toapprove":
                        $options['criteria'][0]['field']      = 12; // status
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = self::SOLVED;
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['field']      = 4; // users_id_assign
                        $options['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['value']      = Session::getLoginUserID();
                        $options['criteria'][1]['link']       = 'AND';

                        $options['criteria'][2]['field']      = 22; // users_id_recipient
                        $options['criteria'][2]['searchtype'] = 'equals';
                        $options['criteria'][2]['value']      = Session::getLoginUserID();
                        $options['criteria'][2]['link']       = 'OR';

                        $options['criteria'][3]['field']      = 12; // status
                        $options['criteria'][3]['searchtype'] = 'equals';
                        $options['criteria'][3]['value']      = self::SOLVED;
                        $options['criteria'][3]['link']       = 'AND';

                        $forcetab                 = 'Ticket$2';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Your tickets to close'), $displayed_row_count, $total_row_count) . "</a>";
                        break;

                    case "observed":
                        $options['criteria'][0]['field']      = 66; // users_id
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = Session::getLoginUserID();
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['field']      = 12; // status
                        $options['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['value']      = 'notold';
                        $options['criteria'][1]['link']       = 'AND';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Your observed tickets'), $displayed_row_count, $total_row_count) . "</a>";
                        break;

                    case "survey":
                        $options['criteria'] = [
                            [
                                'field'       => 12, // status
                                'searchtype'  => 'equals',
                                'value'       => self::CLOSED,
                                'link'        => 'AND',
                            ],
                            [
                                'field'       => 60, // date_created
                                'searchtype'  => 'empty',
                                'value'       => 'NULL',
                                'link'        => 'AND NOT',
                            ],
                            [
                                'link'     => 'AND',
                                'criteria' => [
                                    [
                                        'field'       => 75, // satisfaction survey end_date
                                        'searchtype'  => 'morethan',
                                        'value'       => 'NOW',
                                        'link'        => 'OR',
                                    ],
                                    [
                                        'field'       => 75, // satisfaction survey end_date
                                        'searchtype'  => 'empty',
                                        'value'       => 'NULL',
                                        'link'        => 'OR',
                                    ],
                                ],
                            ],
                            [
                                'field'       => 61, // date_answered
                                'searchtype'  => 'empty',
                                'value'       => 'NULL',
                                'link'        => 'AND',
                            ],
                        ];

                        if (Session::haveRight(Ticket::$rightname, Ticket::SURVEY)) {
                            $options['criteria'][] = [
                                'link'     => 'AND',
                                'criteria' => [
                                    [
                                        'link'        => 'AND',
                                        'field'       => 22, // author
                                        'searchtype'  => 'equals',
                                        'value'       => 'myself',
                                    ],
                                    [
                                        'link'        => 'OR',
                                        'field'       => 4, // requester
                                        'searchtype'  => 'equals',
                                        'value'       => 'myself',
                                    ],
                                ],
                            ];
                        } else {
                            $options['criteria'][] = [
                                'field' => 4, // requester
                                'searchtype' => 'equals',
                                'value' => 'myself',
                                'link' => 'AND',
                            ];
                        }
                        $forcetab                 = 'Ticket$3';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Satisfaction survey'), $displayed_row_count, $total_row_count) . "</a>";
                        break;

                    case "requestbyself":
                    default:
                        $options['criteria'][0]['field']      = 4; // users_id
                        $options['criteria'][0]['searchtype'] = 'equals';
                        $options['criteria'][0]['value']      = Session::getLoginUserID();
                        $options['criteria'][0]['link']       = 'AND';

                        $options['criteria'][1]['field']      = 12; // status
                        $options['criteria'][1]['searchtype'] = 'equals';
                        $options['criteria'][1]['value']      = 'notold';
                        $options['criteria'][1]['link']       = 'AND';

                        $main_header = "<a href=\"" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "\">"
                            . Html::makeTitle(__('Your tickets in progress'), $displayed_row_count, $total_row_count) . "</a>";
                }
            }

            $twig_params = [
                'class'        => 'table table-borderless table-striped table-hover card-table',
                'header_rows'  => [
                    [
                        [
                            'colspan'   => 4,
                            'content'   => $main_header,
                        ],
                    ],
                ],
                'rows'         => [],
            ];

            $i = 0;
            if ($displayed_row_count > 0) {
                $twig_params['header_rows'][] = [
                    [
                        'content'   => __('ID'),
                        'style'     => 'width: 75px',
                    ],
                    [
                        'content'   => _n('Requester', 'Requesters', 1),
                        'style'     => 'width: 20%',
                    ],
                    [
                        'content'   => _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                        'style'     => 'width: 20%',
                    ],
                    __('Description'),
                ];
                foreach ($results as $data) {
                    $showprivate = false;
                    if (Session::haveRight(ITILFollowup::$rightname, ITILFollowup::SEEPRIVATE)) {
                        $showprivate = true;
                    }

                    $job = new self();
                    $rand = mt_rand();
                    $row = [
                        'values' => [],
                    ];
                    if ($job->getFromDBwithData($data['id'])) {
                        $bgcolor = htmlescape($_SESSION["glpipriority_" . $job->fields["priority"]]);
                        $name = htmlescape(sprintf(__('%1$s: %2$s'), __('ID'), $job->fields["id"]));
                        $row['values'][] = [
                            'content' => "<div class='badge_block' style='border-color: $bgcolor'><span style='background: $bgcolor'></span>&nbsp;$name</div>",
                        ];

                        $requesters = [];
                        if (
                            isset($job->users[CommonITILActor::REQUESTER])
                            && count($job->users[CommonITILActor::REQUESTER])
                        ) {
                            foreach ($job->users[CommonITILActor::REQUESTER] as $d) {
                                if ($d["users_id"] > 0) {
                                    $name = '<i class="fs-4 ti ti-user text-muted me-1" aria-hidden="true"></i>'
                                        . htmlescape(getUserName($d["users_id"]));
                                    $requesters[] = $name;
                                } else {
                                    $requesters[] = '<i class="fs-4 ti ti-mail text-muted me-1" aria-hidden="true"></i>'
                                        . htmlescape($d['alternative_email']);
                                }
                            }
                        }

                        if (
                            isset($job->groups[CommonITILActor::REQUESTER])
                            && count($job->groups[CommonITILActor::REQUESTER])
                        ) {
                            foreach ($job->groups[CommonITILActor::REQUESTER] as $d) {
                                $requesters[] = '<i class="fs-4 ti ti-users text-muted me-1" aria-hidden="true"></i>'
                                    . htmlescape(Dropdown::getDropdownName("glpi_groups", $d["groups_id"]));
                            }
                        }
                        $row['values'][] = implode('<br>', $requesters);

                        $associated_elements = [];
                        if ($job->hardwaredatas !== []) {
                            foreach ($job->hardwaredatas as $hardwaredatas) {
                                if ($hardwaredatas->canView()) {
                                    $associated_elements[] = htmlescape($hardwaredatas->getTypeName()) . " - " . "<span class='b'>" . $hardwaredatas->getLink() . "</span>";
                                } elseif ($hardwaredatas) {
                                    $associated_elements[] = htmlescape($hardwaredatas->getTypeName()) . " - " . "<span class='b'>" . htmlescape($hardwaredatas->getNameID()) . "</span>";
                                }
                            }
                        } else {
                            $associated_elements[] = __s('General');
                        }
                        $row['values'][] = implode('<br>', $associated_elements);

                        $link = "<a id='ticket" . $job->getID() . $rand . "' href='" . htmlescape(Ticket::getFormURLWithID($job->fields["id"]));
                        if ($forcetab != '') {
                            $link .= "&amp;forcetab=" . htmlescape($forcetab);
                        }
                        $link .= "'>";
                        $link .= "<span class='b'>" . htmlescape($job->getNameID()) . "</span></a>";
                        $link = sprintf(
                            __s('%1$s (%2$s)'),
                            $link,
                            sprintf(
                                __s('%1$s - %2$s'),
                                $job->numberOfFollowups($showprivate),
                                $job->numberOfTasks($showprivate)
                            )
                        );
                        $link = sprintf(
                            __s('%1$s %2$s'),
                            $link,
                            Html::showToolTip(
                                RichText::getEnhancedHtml($job->fields['content']),
                                ['applyto' => 'ticket' . $job->fields["id"] . $rand,
                                    'display' => false,
                                ]
                            )
                        );
                        $row['values'][] = $link;
                    } else {
                        $row['class'] = 'tab_bg_2';
                        $row['values'] = [
                            [
                                'colspan' => 6,
                                'content' => "<i>" . __s('No ticket in progress.') . "</i>",
                            ],
                        ];
                    }
                    $twig_params['rows'][] = $row;

                    $i++;
                    if ($i == $displayed_row_count) {
                        break;
                    }
                }
            }
            $output = TemplateRenderer::getInstance()->render('components/table.html.twig', $twig_params);
            if ($display) {
                echo $output;
            } else {
                return $output;
            }
        }
    }

    /**
     * Get central count criteria
     *
     * @param bool $foruser Only for current login user as requester or observer (false by default)
     */
    private static function showCentralCountCriteria(bool $foruser): array
    {
        $table = self::getTable();
        $criteria = [
            'SELECT'    => [
                'glpi_tickets.status',
                'COUNT DISTINCT' => ["$table.id AS COUNT"],
            ],
            'FROM'      => $table,
            'WHERE'     => getEntitiesRestrictCriteria($table),
            'GROUPBY'   => 'status',
        ];

        if ($foruser) {
            $criteria = array_merge_recursive($criteria, self::getCriteriaFromProfile());
        }

        return $criteria;
    }

    /**
     * Get tickets count
     *
     * @param bool $foruser  Only for current login user as requester or observer (false by default)
     * @param bool $display  il false return html
     *
     * @return string|false|void
     */
    public static function showCentralCount(bool $foruser = false, bool $display = true)
    {
        global $CFG_GLPI, $DB;

        // show a tab with count of jobs in the central and give link
        if (!Session::haveRight(self::$rightname, self::READALL) && !self::canCreate()) {
            return false;
        }
        if (!Session::haveRight(self::$rightname, self::READALL)) {
            $foruser = true;
        }

        $criteria = self::showCentralCountCriteria($foruser);
        $deleted_criteria = $criteria;
        $criteria['WHERE']['glpi_tickets.is_deleted'] = 0;
        $deleted_criteria['WHERE']['glpi_tickets.is_deleted'] = 1;
        $iterator = $DB->request($criteria);
        $deleted_iterator = $DB->request($deleted_criteria);

        $status = [];
        foreach (self::getAllStatusArray() as $key => $val) {
            $status[$key] = 0;
        }

        foreach ($iterator as $data) {
            $status[$data["status"]] = $data["COUNT"];
        }

        $number_deleted = 0;
        foreach ($deleted_iterator as $data) {
            $number_deleted += $data["COUNT"];
        }

        $options = [
            'criteria' => [],
            'reset'    => 'reset',
        ];
        $options['criteria'][0]['field']      = 12;
        $options['criteria'][0]['searchtype'] = 'equals';
        $options['criteria'][0]['value']      = 'process';
        $options['criteria'][0]['link']       = 'AND';

        $twig_params = [
            'title'  => [
                'text' => self::getTypeName(Session::getPluralNumber()),
                'link' => self::getSearchURL() . "?" . Toolbox::append_params($options),
                'icon'   => self::getIcon(),
            ],
            'items'     => [],
        ];

        if (Session::getCurrentInterface() != "central") {
            $twig_params['title']['button'] = [
                'link'   => $CFG_GLPI["root_doc"] . '/ServiceCatalog',
                'text'   => __('Create a ticket'),
                'icon'   => 'ti ti-plus',
            ];
        }

        if (Session::haveRightsOr(TicketValidation::$rightname, TicketValidation::getValidateRights())) {
            $number_waitapproval = TicketValidation::getNumberToValidate(Session::getLoginUserID());

            $opt = [
                'criteria' => [],
                'reset'    => 'reset',
            ];
            $opt['criteria'][0]['field']      = 55; // validation status
            $opt['criteria'][0]['searchtype'] = 'equals';
            $opt['criteria'][0]['value']      = CommonITILValidation::WAITING;
            $opt['criteria'][0]['link']       = 'AND';

            $opt['criteria'][1]['criteria'][0]['field']      = 59; // validation aprobator
            $opt['criteria'][1]['criteria'][0]['searchtype'] = 'equals';
            $opt['criteria'][1]['criteria'][0]['value']      = 'myself'; // Resolved as current user's ID
            $opt['criteria'][1]['criteria'][1]['field']      = 195; // validation aprobator substitute user
            $opt['criteria'][1]['criteria'][1]['searchtype'] = 'equals';
            $opt['criteria'][1]['criteria'][1]['value']      = 'myself'; // Resolved as current user's ID
            $opt['criteria'][1]['criteria'][1]['link']       = 'OR';
            $opt['criteria'][1]['criteria'][2]['field']      = 196; // validation aprobator group
            $opt['criteria'][1]['criteria'][2]['searchtype'] = 'equals';
            $opt['criteria'][1]['criteria'][2]['value']      = 'mygroups'; // Resolved as groups the current user belongs to
            $opt['criteria'][1]['criteria'][2]['link']       = 'OR';
            $opt['criteria'][1]['criteria'][3]['field']      = 197; // validation aprobator group
            $opt['criteria'][1]['criteria'][3]['searchtype'] = 'equals';
            $opt['criteria'][1]['criteria'][3]['value']      = 'myself'; // Resolved as groups the current user belongs to
            $opt['criteria'][1]['criteria'][3]['link']       = 'OR';
            $opt['criteria'][1]['link']       = 'AND';

            $opt['criteria'][2]['field']      = 12; // ticket status
            $opt['criteria'][2]['searchtype'] = 'equals';
            $opt['criteria'][2]['value']      = 'notold';
            $opt['criteria'][2]['link']       = 'AND';

            $twig_params['items'][] = [
                'link'    => self::getSearchURL() . "?" . Toolbox::append_params($opt),
                'text'    => __('Tickets waiting for your approval'),
                'icon'    => 'ti ti-check',
                'count'   => $number_waitapproval,
            ];
        }

        foreach ($status as $key => $val) {
            $options['criteria'][0]['value'] = $key;
            $twig_params['items'][] = [
                'link'   => self::getSearchURL() . "?" . Toolbox::append_params($options),
                'text'   => self::getStatus($key),
                'icon'   => self::getStatusClass($key),
                'count'  => $val,
            ];
        }

        $options['criteria'][0]['value'] = 'all';
        $options['is_deleted']  = 1;
        $twig_params['items'][] = [
            'link'   => self::getSearchURL() . "?" . Toolbox::append_params($options),
            'text'   => __('Deleted'),
            'icon'   => 'ti ti-trash bg-red-lt',
            'count'  => $number_deleted,
        ];

        $output = TemplateRenderer::getInstance()->render('central/lists/itemtype_count.html.twig', $twig_params);
        if ($display) {
            echo $output;
        } else {
            return $output;
        }
    }


    /**
     * @return void
     */
    public static function showCentralNewList()
    {
        global $DB;

        if (!Session::haveRightsOr(self::$rightname, [self::READALL, self::READNEWTICKET])) {
            return;
        }

        $criteria = self::getCommonCriteria();
        $criteria['WHERE'] = [
            self::getTable() . '.status'       => self::INCOMING,
            'is_deleted'   => 0,
        ] + getEntitiesRestrictCriteria(self::getTable());
        $criteria['LIMIT'] = (int) $_SESSION['glpilist_limit'];
        $iterator = $DB->request($criteria);
        $number = count($iterator);

        if ($number > 0) {
            Session::initNavigateListItems(self::class);

            $options = [
                'criteria' => [],
                'reset'    => 'reset',
            ];
            $options['criteria'][0]['field']      = 12;
            $options['criteria'][0]['searchtype'] = 'equals';
            $options['criteria'][0]['value']   = self::INCOMING;
            $options['criteria'][0]['link']       = 'AND';

            echo "<div class='center'><table class='tab_cadre_fixe' style='min-width: 85%'>";
            //TRANS: %d is the number of new tickets
            echo "<tr><th colspan='12'>" . sprintf(_sn('%d new ticket', '%d new tickets', $number), $number);
            echo "<a href='" . htmlescape(Ticket::getSearchURL() . "?" . Toolbox::append_params($options)) . "'>" . __s('Show all') . "</a>";
            echo "</th></tr>";

            self::commonListHeader();

            foreach ($iterator as $data) {
                Session::addToNavigateListItems(self::class, $data["id"]);
                self::showShort($data["id"]);
            }
            echo "</table></div>";
        } else {
            echo "<div class='center'>";
            echo "<table class='tab_cadre_fixe' style='min-width: 85%'>";
            echo "<tr><th>" . __s('No ticket found.') . "</th></tr>";
            echo "</table>";
            echo "</div><br>";
        }
    }

    /**
     * Display tickets for an item
     *
     * Will also display tickets of linked items
     *
     * @param CommonDBTM $item         CommonDBTM object
     * @param int    $withtemplate (default 0)
     *
     * @return void|false (display a table)
     **/
    public static function showListForItem(CommonDBTM $item, $withtemplate = 0)
    {
        if (
            !Session::haveRightsOr(
                self::$rightname,
                [self::READALL, self::READMY, self::READASSIGN, CREATE]
            )
            && !Session::haveRightsOr(TicketValidation::$rightname, TicketValidation::getValidateRights())
        ) {
            return false;
        }

        if ($item->isNewID($item->getID())) {
            return false;
        }

        $options = [
            'metacriteria' => [],
        ];

        if ($item instanceof Group) {
            // Mini search engine
            /** @var Group $item */
            if ($item->haveChildren()) {
                $tree = (int) Session::getSavedOption(self::class, 'tree', 0);
                TemplateRenderer::getInstance()->display('components/form/item_itilobject_group.html.twig', [
                    'tree' => $tree,
                ]);
            } else {
                $tree = 0;
            }
        }

        Item_Ticket::showListForItem($item, $withtemplate, $options);
    }

    /**
     * @param int $ID
     * @param string $forcetab name of the tab to force at the display (default '')
     *
     * @return void
     */
    public static function showVeryShort($ID, $forcetab = '')
    {
        // Prints a job in short form
        // Should be called in a <table>-segment
        // Print links or not in case of user view
        // Make new job object and fill it from database, if success, print it
        $showprivate = false;
        if (Session::haveRight(ITILFollowup::$rightname, ITILFollowup::SEEPRIVATE)) {
            $showprivate = true;
        }

        $job  = new self();
        $rand = mt_rand();
        if ($job->getFromDBwithData($ID)) {
            $bgcolor = htmlescape($_SESSION["glpipriority_" . $job->fields["priority"]]);
            $name    = htmlescape(sprintf(__('%1$s: %2$s'), __('ID'), $job->fields["id"]));
            // $rand    = mt_rand();
            echo "<tr class='tab_bg_2'>";
            echo "<td>
            <div class='badge_block' style='border-color: $bgcolor'>
               <span style='background: $bgcolor'></span>&nbsp;$name
            </div>
         </td>";
            echo "<td>";

            if (
                isset($job->users[CommonITILActor::REQUESTER])
                && count($job->users[CommonITILActor::REQUESTER])
            ) {
                foreach ($job->users[CommonITILActor::REQUESTER] as $d) {
                    $user = new User();
                    if ($d["users_id"] > 0 && $user->getFromDB($d["users_id"])) {
                        $name     = "<span class='b'>" . htmlescape($user->getName()) . "</span>";
                        $name     = sprintf(
                            __s('%1$s %2$s'),
                            $name,
                            Html::showToolTip(
                                $user->getInfoCard(),
                                [
                                    'link'    => $user->getLinkURL(),
                                    'display' => false,
                                ]
                            )
                        );
                        echo $name;
                    } else {
                        echo htmlescape($d['alternative_email']) . "&nbsp;";
                    }
                    echo "<br>";
                }
            }

            if (
                isset($job->groups[CommonITILActor::REQUESTER])
                && count($job->groups[CommonITILActor::REQUESTER])
            ) {
                foreach ($job->groups[CommonITILActor::REQUESTER] as $d) {
                    echo htmlescape(Dropdown::getDropdownName("glpi_groups", $d["groups_id"]));
                    echo "<br>";
                }
            }

            echo "</td>";

            echo "<td>";
            if ($job->hardwaredatas !== []) {
                foreach ($job->hardwaredatas as $hardwaredatas) {
                    if ($hardwaredatas->canView()) {
                        echo htmlescape($hardwaredatas->getTypeName()) . " - ";
                        echo "<span class='b'>" . $hardwaredatas->getLink() . "</span><br/>";
                    } elseif ($hardwaredatas) {
                        echo htmlescape($hardwaredatas->getTypeName()) . " - ";
                        echo "<span class='b'>" . htmlescape($hardwaredatas->getNameID()) . "</span><br/>";
                    }
                }
            } else {
                echo __s('General');
            }
            echo "<td>";

            $link = "<a id='ticket" . htmlescape($job->fields["id"] . $rand) . "' href='" . htmlescape(Ticket::getFormURLWithID($job->fields["id"]));
            if ($forcetab != '') {
                $link .= "&amp;forcetab=" . htmlescape($forcetab);
            }
            $link   .= "'>";
            $link   .= "<span class='b'>" . htmlescape($job->getNameID()) . "</span></a>";
            $link    = sprintf(
                __s('%1$s (%2$s)'),
                $link,
                sprintf(
                    __s('%1$s - %2$s'),
                    $job->numberOfFollowups($showprivate),
                    $job->numberOfTasks($showprivate)
                )
            );
            $link    = sprintf(
                __s('%1$s %2$s'),
                $link,
                Html::showToolTip(
                    RichText::getEnhancedHtml($job->fields['content']),
                    ['applyto' => 'ticket' . $job->fields["id"] . $rand,
                        'display' => false,
                    ]
                )
            );
            echo $link;
            echo "</td>";

            // Finish Line
            echo "</tr>";
        } else {
            echo "<tr class='tab_bg_2'>";
            echo "<td colspan='6' ><i>" . __s('No ticket in progress.') . "</i></td></tr>";
        }
    }


    public static function getCommonCriteria()
    {
        $criteria = parent::getCommonCriteria();

        $criteria['LEFT JOIN']['glpi_tickettasks'] = [
            'ON' => [
                self::getTable()     => 'id',
                'glpi_tickettasks'   => 'tickets_id',
            ],
        ];

        $criteria['LEFT JOIN']['glpi_ticketvalidations'] = [
            'ON' => [
                self::getTable()         => 'id',
                'glpi_ticketvalidations' => 'tickets_id',
            ],
        ];

        $criteria['LEFT JOIN'][Item_Ola::getTable()] = [
            'ON' => [
                self::getTable() => 'id',
                Item_Ola::getTable() => 'items_id',
                [
                    'AND' => ['glpi_items_olas.itemtype' => Ticket::class],
                ],
            ],
        ];

        return $criteria;
    }


    /**
     * @param $output
     **/
    public static function showPreviewAssignAction($output)
    {

        //If ticket is assign to an object, display this information first
        if (
            isset($output["entities_id"])
            && isset($output["items_id"])
            && isset($output["itemtype"])
        ) {
            if ($item = getItemForItemtype($output["itemtype"])) {
                if ($item->getFromDB($output["items_id"])) {
                    echo "<tr class='tab_bg_2'>";
                    echo "<td>" . __s('Assign equipment') . "</td>";

                    echo "<td>" . $item->getLink(['comments' => true]) . "</td>";
                    echo "</tr>";
                }
            }

            unset($output["items_id"]);
            unset($output["itemtype"]);
        }
        unset($output["entities_id"]);
        return $output;
    }

    /**
     * Give cron information
     *
     * @param string $name  Task's name
     *
     * @return array Array of information
     **/
    public static function cronInfo($name)
    {

        switch ($name) {
            case 'closeticket':
                return ['description' => __('Automatic tickets closing')];

            case 'alertnotclosed':
                return ['description' => __('Not solved tickets')];

            case 'purgeticket':
                return [
                    'description' => __('Automatic closed tickets purge'),
                    'parameter' => __('Maximum number of tickets purged per entity (0 = unlimited)'),
                ];

            case 'createinquestticket':
                return ['description' => __('Generation of tickets satisfaction surveys')];
        }
        return [];
    }


    /**
     * Cron for ticket's automatic close
     *
     * @param CronTask $task
     *
     * @return int (0 : nothing done - 1 : done)
     **/
    public static function cronCloseTicket($task)
    {
        global $DB;

        $ticket = new self();

        // Recherche des entit??s
        $tot = 0;

        $entities = $DB->request(
            [
                'SELECT' => 'id',
                'FROM'   => Entity::getTable(),
            ]
        );
        foreach ($entities as $entity) {
            $delay  = Entity::getUsedConfig('autoclose_delay', $entity['id'], '', Entity::CONFIG_NEVER);
            if ($delay >= 0) {
                $criteria = [
                    'FROM'   => self::getTable(),
                    'WHERE'  => [
                        'entities_id'  => $entity['id'],
                        'status'       => self::SOLVED,
                        'is_deleted'   => 0,
                    ],
                ];

                if ($delay > 0) {
                    $calendars_id = Entity::getUsedConfig(
                        'calendars_strategy',
                        $entity['id'],
                        'calendars_id',
                        0
                    );
                    $calendar = new Calendar();
                    if ($calendars_id > 0 && $calendar->getFromDB($calendars_id) && $calendar->hasAWorkingDay()) {
                        $end_date = $calendar->computeEndDate(
                            date('Y-m-d H:i:s'),
                            - $delay * DAY_TIMESTAMP,
                            0,
                            true
                        );
                        $criteria['WHERE']['solvedate'] = ['<=', $end_date];
                    } else {
                        // no calendar, remove all days
                        $criteria['WHERE'][] = new QueryExpression(
                            QueryFunction::dateAdd(
                                date: new QueryIdentifier('solvedate'),
                                interval: $delay,
                                interval_unit: 'DAY'
                            ) . ' < ' . QueryFunction::now()
                        );
                    }
                }

                $nb = 0;
                $iterator = $DB->request($criteria);
                foreach ($iterator as $tick) {
                    $ticket->update([
                        'id'           => $tick['id'],
                        'status'       => self::CLOSED,
                        '_auto_update' => true,
                    ]);
                    $nb++;
                }

                if ($nb) {
                    $tot += $nb;
                    $task->addVolume($nb);
                    $task->log(Dropdown::getDropdownName('glpi_entities', $entity['id']) . " : $nb");
                }
            }
        }

        return ($tot > 0 ? 1 : 0);
    }


    /**
     * Cron for alert old tickets which are not solved
     *
     * @param CronTask $task
     *
     * @return int (0 : nothing done - 1 : done)
     **/
    public static function cronAlertNotClosed($task)
    {
        global $CFG_GLPI, $DB;

        if (!$CFG_GLPI["use_notifications"]) {
            return 0;
        }
        // Recherche des entit??s
        $tot = 0;
        foreach (Entity::getEntitiesToNotify('notclosed_delay') as $entity => $value) {
            $iterator = $DB->request([
                'FROM'   => self::getTable(),
                'WHERE'  => [
                    'entities_id'  => $entity,
                    'is_deleted'   => 0,
                    'status'       => [
                        self::INCOMING,
                        self::ASSIGNED,
                        self::PLANNED,
                        self::WAITING,
                    ],
                    'closedate'    => null,
                    new QueryExpression(
                        QueryFunction::dateAdd(
                            date: new QueryIdentifier('date'),
                            interval: $value,
                            interval_unit: 'DAY'
                        ) . ' < ' . QueryFunction::now()
                    ),
                ],
            ]);
            $tickets = [];
            foreach ($iterator as $tick) {
                $tickets[] = $tick;
            }

            if ($tickets !== []) {
                if (
                    NotificationEvent::raiseEvent(
                        'alertnotclosed',
                        new self(),
                        ['items'       => $tickets,
                            'entities_id' => $entity,
                        ]
                    )
                ) {
                    $tot += count($tickets);
                    $task->addVolume(count($tickets));
                    $task->log(sprintf(
                        __('%1$s: %2$s'),
                        Dropdown::getDropdownName('glpi_entities', $entity),
                        count($tickets)
                    ));
                }
            }
        }

        return ($tot > 0 ? 1 : 0);
    }

    /**
     * Cron for ticket's automatic purge
     *
     * @param CronTask $task CronTask object
     *
     * @return int (0 : nothing done - 1 : done)
     **/
    public static function cronPurgeTicket(CronTask $task)
    {
        global $DB;

        $ticket = new self();

        //search entities
        $tot = 0;

        $entities = $DB->request(
            [
                'SELECT' => 'id',
                'FROM'   => Entity::getTable(),
            ]
        );

        $max = (int) ($task->fields['param'] ?? 0);

        foreach ($entities as $entity) {
            $delay  = Entity::getUsedConfig('autopurge_delay', $entity['id'], '', Entity::CONFIG_NEVER);
            if ($delay >= 0) {
                $criteria = [
                    'FROM'   => $ticket->getTable(),
                    'WHERE'  => [
                        'entities_id'  => $entity['id'],
                        'status'       => $ticket->getClosedStatusArray(),
                    ],
                ];

                if ($delay > 0) {
                    // remove all days
                    $criteria['WHERE'][] = new QueryExpression(
                        QueryFunction::dateAdd(
                            date: new QueryIdentifier('closedate'),
                            interval: $delay,
                            interval_unit: 'DAY'
                        ) . ' < ' . QueryFunction::now()
                    );
                }

                if ($max > 0) {
                    $criteria['LIMIT'] = $max;
                }

                $iterator = $DB->request($criteria);
                $nb = 0;

                foreach ($iterator as $tick) {
                    $ticket->delete(
                        [
                            'id'           => $tick['id'],
                            '_auto_update' => true,
                        ],
                        true
                    );
                    $nb++;
                }

                if ($nb) {
                    $tot += $nb;
                    $task->addVolume($nb);
                    $task->log(Dropdown::getDropdownName('glpi_entities', $entity['id']) . " : $nb");
                }
            }
        }

        return ($tot > 0 ? 1 : 0);
    }

    /**
     * Cron for automatically creating tickets satisfaction surveys
     *
     * @param CronTask $task
     *
     * @return int (0 : nothing done - 1 : done)
     **/
    public static function cronCreateInquestTicket($task)
    {
        return parent::cronCreateInquest($task);
    }


    /**
     * @since 0.85
     *
     * @see commonDBTM::getRights()
     **/
    public function getRights($interface = 'central')
    {

        $values = parent::getRights();
        unset($values[READ]);
        $values[self::READMY]    = __('See my ticket');
        //TRANS: short for : See tickets created by my groups
        $values[self::READGROUP] = ['short' => __('See group ticket'),
            'long'  => __('See tickets created by my groups'),
        ];
        if ($interface == 'central') {
            $values[self::READALL]        = __('See all tickets');
            //TRANS: short for : See assigned tickets (group associated)
            $values[self::READASSIGN]     = ['short' => __('See assigned'),
                'long'  => __('See assigned tickets'),
            ];
            //TRANS: short for : Assign a ticket
            $values[self::ASSIGN]         = ['short' => __('Assign'),
                'long'  => __('Assign a ticket'),
            ];
            //TRANS: short for : Steal a ticket
            $values[self::STEAL]          = ['short' => __('Steal'),
                'long'  => __('Steal a ticket'),
            ];
            //TRANS: short for : To be in charge of a ticket
            $values[self::OWN]            = ['short' => __('Be in charge'),
                'long'  => __('To be in charge of a ticket'),
            ];
            $values[self::CHANGEPRIORITY] = __('Change the priority');
            $values[self::SURVEY]         = ['short' => __('Approve solution/Reply survey (my ticket)'),
                'long'  => __('Approve solution and reply to survey for ticket created by me'),
            ];
            $values[self::READNEWTICKET]       = __('View new tickets');
        }
        if ($interface == 'helpdesk') {
            unset($values[UPDATE], $values[DELETE], $values[PURGE]);
        }
        return $values;
    }

    /**
     * Convert img of the collector for ticket
     *
     * @since 0.85
     *
     * @param string $html  html content of input
     * @param array  $files filenames
     * @param array  $tags  image tags
     *
     * @return string html content
     **/
    public static function convertContentForTicket($html, $files, $tags)
    {
        $src_patterns = [
            'src\s*=\s*"[^"]+"',    // src="image.png"
            "src\s*=\s*'[^']+'",    // src='image.png'
            'src\s*=[^\s>]+',       // src=image.png
        ];
        $matches = [];
        if (preg_match_all('/(' . implode('|', $src_patterns) . ')/', $html, $matches, PREG_PATTERN_ORDER) > 0) {
            foreach ($matches[0] as $src_attr) {
                // Set tag if image matches
                foreach ($files as $data => $filename) {
                    if (preg_match("/" . preg_quote($data, '/') . "/i", $src_attr)) {
                        $html = preg_replace_callback(
                            "/<img[^>]*" . preg_quote($src_attr, '/') . "[^>]*>/s",
                            function ($img_matches) use ($tags, $filename) {
                                $img_tag = $img_matches[0];

                                // Extract width attribute if present
                                $width_attr = '';
                                if (preg_match('/\bwidth\s*=\s*["\']?(\d+)["\']?/i', $img_tag, $w_matches)) {
                                    $width_attr = ' width="' . (int) $w_matches[1] . '"';
                                }

                                // Extract height attribute if present
                                $height_attr = '';
                                if (preg_match('/\bheight\s*=\s*["\']?(\d+)["\']?/i', $img_tag, $h_matches)) {
                                    $height_attr = ' height="' . (int) $h_matches[1] . '"';
                                }

                                // Return an img tag with the tag as id, preserving width/height
                                return '<img id="' . htmlescape($tags[$filename]) . '"' . $width_attr . $height_attr . '>';
                            },
                            $html
                        );
                    }
                }
            }
        }

        return $html;
    }

    /**
     * Get correct Calendar: Entity or Sla
     *
     * @since 10.0.4 $slm_type parameter added
     *
     * @param SLM::TTO|SLM::TTR $slm_type Type of SLA, can be SLM::TTO or SLM::TTR
     *
     **/
    public function getCalendar(int $slm_type = SLM::TTR)
    {
        [, $sla_field] = SLA::getFieldNames($slm_type);

        if (isset($this->fields[$sla_field]) && $this->fields[$sla_field] > 0) {
            $sla = new SLA();
            if ($sla->getFromDB($this->fields[$sla_field])) {
                if (!$sla->fields['use_ticket_calendar']) {
                    return $sla->fields['calendars_id'];
                }
            }
        }
        return parent::getCalendar();
    }


    public function getValueToSelect($field_id_or_search_options, $name = '', $values = '', $options = [])
    {
        if (isset($field_id_or_search_options['linkfield'])) {
            switch ($field_id_or_search_options['linkfield']) {
                case 'requesttypes_id':
                    if (isset($field_id_or_search_options['joinparams']) && Toolbox::in_array_recursive('glpi_itilfollowups', $field_id_or_search_options['joinparams'])) {
                        $opt = ['is_itilfollowup' => 1];
                    } else {
                        $opt = [
                            'OR' => [
                                'is_mail_default' => 1,
                                'is_ticketheader' => 1,
                            ],
                        ];
                    }
                    if ($field_id_or_search_options['linkfield']  == $name) {
                        $opt['is_active'] = 1;
                    }
                    if (isset($options['condition'])) {
                        if (!is_array($options['condition'])) {
                            $options['condition'] = [$options['condition']];
                        }
                        $opt = array_merge($opt, $options['condition']);
                    }
                    $options['condition'] = $opt;
                    break;
            }
        }
        return parent::getValueToSelect($field_id_or_search_options, $name, $values, $options);
    }

    /**
     * @return void
     */
    public function showStatsDates()
    {
        // function to get strtotime safely, do not use if string is supposed to always be defined
        $safe_get_strtime = static function ($date_string): ?int {
            try {
                return strtotime((string) $date_string);
            } catch (DatetimeException $e) {
                return null;
            }
        };
        $now                      = Session::getCurrentTime() ? strtotime(Session::getCurrentTime()) : time();
        $date_creation            = $safe_get_strtime($this->fields['date']);
        // Tickets created before 10.0.4 do not have takeintoaccountdate field, use old and incorrect computation for those cases
        $date_takeintoaccount     = $safe_get_strtime($this->fields['takeintoaccountdate']);
        if ($date_takeintoaccount === 0 && $this->fields['takeintoaccount_delay_stat'] > 0 && $date_creation > 0) {
            $date_takeintoaccount = $date_creation + $this->fields['takeintoaccount_delay_stat'];
        }
        $time_to_own              = $safe_get_strtime($this->fields['time_to_own']);

        $dates_olas = [];
        $ola = new OLA();
        foreach ($this->getOlasData() as $ola_data) {
            $ola->getFromDB($ola_data['olas_id']);

            $due_time = $safe_get_strtime($ola_data['due_time']);
            $key = $due_time . '_ola_' . $ola_data['olas_id'] . '_due_time';
            $label = htmlescape(__('OLA') . ' ' . OLA::getOneTypeName($ola_data['type']) . ' ' . $ola_data['name'] . ' ' . __('due time'));
            $label .= '<a href="' . htmlescape($ola->getLinkURL()) . '"><i class="ti ti-stopwatch slt" title="' . htmlescape($ola->getName()) . '"></i></a>';

            $dates_olas[$key] = [
                'timestamp' => $due_time,
                'label'     => $label,
                'class'     => $ola_data['is_late'] ? 'passed' : 'checked',
            ];

        }
        $time_to_resolve          = $safe_get_strtime($this->fields['time_to_resolve']);
        $solvedate                = $safe_get_strtime($this->fields['solvedate']);
        $closedate                = $safe_get_strtime($this->fields['closedate']);
        $goal_takeintoaccount     = ($date_takeintoaccount > 0 ? $date_takeintoaccount : $now);
        $goal_solvedate           = ($solvedate > 0 ? $solvedate : $now);

        $sla = new SLA();
        $sla_tto_link = $sla_ttr_link = "";

        if ($sla->getFromDB($this->fields['slas_id_tto'])) {
            $sla_tto_link = "<a href='" . htmlescape($sla->getLinkURL()) . "'>
                          <i class='ti ti-stopwatch slt' title='" . htmlescape($sla->getName()) . "'></i></a>";
        }
        if ($sla->getFromDB($this->fields['slas_id_ttr'])) {
            $sla_ttr_link = "<a href='" . htmlescape($sla->getLinkURL()) . "'>
                          <i class='ti ti-stopwatch slt' title='" . htmlescape($sla->getName()) . "'></i></a>";
        }

        $dates = $dates_olas;
        $dates = array_merge($dates, [
            $date_creation . '_date_creation' => [
                'timestamp' => $date_creation,
                'label'     => __('Opening date'),
                'class'     => 'creation',
            ],
            $date_takeintoaccount . '_date_takeintoaccount' => [
                'timestamp' => $date_takeintoaccount,
                'label'     => __('Take into account'),
                'class'     => 'checked',
            ],
            $time_to_own . '_time_to_own' => [
                'timestamp' => $time_to_own,
                'label'     => __('Time to own') . " " . $sla_tto_link,
                'class'     => ($time_to_own < $goal_takeintoaccount
                               ? 'passed' : '') . " "
                           . ($date_takeintoaccount != ''
                               ? 'checked' : ''),
            ],
            $time_to_resolve . '_time_to_resolve' => [
                'timestamp' => $time_to_resolve,
                'label'     => __('Time to resolve') . " " . $sla_ttr_link,
                'class'     => ($time_to_resolve < $goal_solvedate
                               ? 'passed' : '') . " "
                           . ($solvedate != ''
                               ? 'checked' : ''),
            ],
            $solvedate . '_solvedate' => [
                'timestamp' => $solvedate,
                'label'     => __('Resolution date'),
                'class'     => 'checked',
            ],
            $closedate . '_closedate' => [
                'timestamp' => $closedate,
                'label'     => __('Closing date'),
                'class'     => 'end',
            ],
        ]);

        Html::showDatesTimelineGraph([
            'title'   => _n('Date', 'Dates', Session::getPluralNumber()),
            'dates'   => $dates,
            'add_now' => $this->fields['closedate'] == "",
        ]);
    }

    protected function fillInputForBusinessRules(array &$input)
    {
        parent::fillInputForBusinessRules($input);

        // add SLA/OLA (for business rules)
        if (!$this->isNewItem()) {
            // sla
            foreach ([SLM::TTR, SLM::TTO] as $slmType) {
                [$dateField, $slaField] = SLA::getFieldNames($slmType);
                if (!isset($input[$slaField]) && isset($this->fields[$slaField]) && $this->fields[$slaField] > 0) {
                    $input[$slaField] = $this->fields[$slaField];
                }
            }
        }

        // ola - currently associated ola
        // if $input_['_olas_id'] + _la_update is set, we are updating/adding ola
        // otherwise, use the current associated ola data
        $input['_olas_id_rule_criteria'] = (isset($input['_la_update']) && isset($input['_olas_id']))
            ? $input['_olas_id']
            : array_column($this->getOlasData(), 'olas_id');
    }

    /**
     * Build parent condition for search
     *
     * @param string $fieldID field used in the condition: tickets_id, items_id
     * @param string $table   table name to qualify column references; prevents MySQL 1052 when JOINed tables share the same column name
     *
     * @return string
     */
    public static function buildCanViewCondition(string $fieldID, string $table = '')
    {

        $condition = "";
        $user   = Session::getLoginUserID();
        $groups = "'" . implode("','", $_SESSION['glpigroups']) . "'";

        $requester = CommonITILActor::REQUESTER;
        $assign    = CommonITILActor::ASSIGN;
        $obs       = CommonITILActor::OBSERVER;

        // Avoid empty IN ()
        if ($groups == "''") {
            $groups = '-1';
        }

        $field_ref = $table ? "`$table`.`$fieldID`" : "`$fieldID`";

        if (Session::haveRight(Ticket::$rightname, Ticket::READMY)) {
            // Add tickets where the users is requester, observer or recipient
            // Subquery for requester/observer user
            $user_query = "SELECT `tickets_id`
            FROM `glpi_tickets_users`
            WHERE `users_id` = '$user' AND type IN ($requester, $obs)";
            $condition .= "OR $field_ref IN ($user_query) ";

            // Subquery for recipient
            $recipient_query = "SELECT `id`
            FROM `glpi_tickets`
            WHERE `users_id_recipient` = '$user'";
            $condition .= "OR $field_ref IN ($recipient_query) ";
        }

        if (Session::haveRight(Ticket::$rightname, Ticket::READGROUP)) {
            // Add tickets where the users is in a requester or observer group
            // Subquery for requester/observer group
            $group_query = "SELECT `tickets_id`
            FROM `glpi_groups_tickets`
            WHERE `groups_id` IN ($groups) AND type IN ($requester, $obs)";
            $condition .= "OR $field_ref IN ($group_query) ";
        }

        if (
            Session::haveRightsOr(Ticket::$rightname, [
                Ticket::OWN,
                Ticket::READASSIGN,
            ])
        ) {
            // Add tickets where the users is assigned
            // Subquery for assigned user
            $user_query = "SELECT `tickets_id`
            FROM `glpi_tickets_users`
            WHERE `users_id` = '$user' AND type = $assign";
            $condition .= "OR $field_ref IN ($user_query) ";
        }

        if (Session::haveRight(Ticket::$rightname, Ticket::READASSIGN)) {
            // Add tickets where the users is part of an assigned group
            // Subquery for assigned group
            $group_query = "SELECT `tickets_id`
            FROM `glpi_groups_tickets`
            WHERE `groups_id` IN ($groups) AND type = $assign";
            $condition .= "OR $field_ref IN ($group_query) ";

            if (Session::haveRight(Ticket::$rightname, Ticket::READNEWTICKET)) {
                // Add new tickets
                $tickets_query = "SELECT `id`
               FROM `glpi_tickets`
               WHERE `status` = '" . CommonITILObject::INCOMING . "'";
                $condition .= "OR $field_ref IN ($tickets_query) ";
            }
        }

        if (
            Session::haveRightsOr(TicketValidation::$rightname, [
                TicketValidation::VALIDATEINCIDENT,
                TicketValidation::VALIDATEREQUEST,
            ])
        ) {
            // Add tickets where the users is the validator
            // Subquery for validator
            $validation_query = "SELECT `tickets_id`
            FROM `glpi_ticketvalidations`
            WHERE (`itemtype_target` = 'User' AND `items_id_target` = '$user')
                OR (`itemtype_target` = 'Group' AND `items_id_target` IN (SELECT `glpi_groups_users`.`groups_id` FROM `glpi_groups_users` WHERE `glpi_groups_users`.`users_id` = '$user'))";
            $condition .= "OR $field_ref IN ($validation_query) ";
        }

        return $condition;
    }

    public function getForbiddenSingleMassiveActions()
    {
        $excluded = parent::getForbiddenSingleMassiveActions();
        if (in_array($this->fields['status'], static::getClosedStatusArray())) {
            //for closed Tickets, only keep transfer and unlock
            $excluded[] = 'TicketValidation:submit_validation';
            $excluded[] = 'Ticket:*';
            $excluded[] = 'ITILFollowup:*';
            $excluded[] = 'Document_Item:*';
        }

        $excluded[] = 'Ticket_Ticket:add';
        $excluded[] = 'Ticket:resolve_tickets';

        return $excluded;
    }

    public function getWhitelistedSingleMassiveActions()
    {
        $whitelist = parent::getWhitelistedSingleMassiveActions();

        if (!in_array($this->fields['status'], static::getClosedStatusArray())) {
            $whitelist[] = 'Item_Ticket:add_item';
        }

        return $whitelist;
    }

    /**
     * Merge one or more tickets into another existing ticket.
     * Optionally sub-items like followups, documents, and tasks can be copied into the merged ticket.
     * If a ticket cannot be merged, the process continues on to the next ticket.
     * @param int   $merge_target_id The ID of the ticket that the other tickets will be merged into
     * @param array $ticket_ids Array of IDs of tickets to merge into the ticket with ID $merge_target_id
     * @param array $params Array of parameters for the ticket merge.
     *       linktypes - Array of itemtypes that will be duplicated into the ticket $merge_target_id.
     *                By default, no sub-items are copied. Currently supported link types are ITILFollowup, Document, and TicketTask.
     *       full_transaction - Boolean value indicating if the entire merge must complete successfully, or if partial merges are allowed.
     *                By default, the full merge must complete. On failure, all database operations performed are rolled back.
     *       link_type - Integer indicating the link type of the merged tickets (See types in Ticket_Ticket).
     *                By default, this is CommonITILObject_CommonITILObject::SON_OF. To disable linking, use 0 or a negative value.
     *       append_actors - Array of actor types to migrate into the ticket $merge_ticket. See types in CommonITILActor.
     *                By default, all actors are added to the ticket.
     * @param array $status Reference array that this function uses to store the status of each ticket attempted to be merged.
     *                   id => status (0 = Success, 1 = Error, 2 = Insufficient Rights).
     * @return bool  True if the merge was successful if "full_transaction" is true.
     *                      Otherwise, true if any ticket was successfully merged.
     * @since 9.5.0
     */
    public static function merge(int $merge_target_id, array $ticket_ids, array &$status, array $params = [])
    {
        global $DB;
        $p = [
            'linktypes'          => [],
            'full_transaction'   => true,
            'link_type'          => CommonITILObject_CommonITILObject::SON_OF,
            'append_actors'      => [CommonITILActor::REQUESTER, CommonITILActor::OBSERVER, CommonITILActor::ASSIGN],
        ];
        $p = array_replace($p, $params);
        $ticket = new Ticket();
        $merge_target = new Ticket();
        $merge_target->getFromDB($merge_target_id);
        $fup = new ITILFollowup();
        $document_item = new Document_Item();
        $task = new TicketTask();

        if (!$merge_target->canAddFollowups()) {
            foreach ($ticket_ids as $id) {
                Toolbox::logDebug(sprintf(__('Not enough rights to merge tickets %d and %d'), $merge_target_id, $id));
                // Set status = 2 : Rights issue
                $status[$id] = 2;
            }
            return false;
        }

        if ($p['full_transaction']) {
            $DB->beginTransaction();
        }

        $can_update_merge_target = $merge_target->can($merge_target->getID(), UPDATE);
        $can_add_document = $merge_target->canAddItem('Document');
        foreach ($ticket_ids as $id) {
            try {
                if (!$p['full_transaction']) {
                    $DB->beginTransaction();
                }
                if ($can_update_merge_target && $ticket->can($id, DELETE)) {
                    if (!$ticket->getFromDB($id)) {
                        //Cannot retrieve ticket. Abort/fail the merge
                        throw new RuntimeException(sprintf(__('Failed to load ticket %d'), $id), 1);
                    }
                    if ($ticket->fields['id'] == $merge_target_id) {
                        // Cannot merge a ticket into itself. Abort/fail the merge
                        throw new RuntimeException(sprintf(__('Cannot merge ticket %d into itself'), $id), 1);
                    }
                    if ($ticket->isDeleted()) {
                        //ignore deleted tickets
                        continue;
                    }

                    $tt = new Ticket_Ticket();
                    if ($p['link_type'] > 0 && $p['link_type'] < 5) {
                        // Clean up any existing links between the tickets to avoid duplicates
                        $tt->deleteByCriteria([
                            'OR' => [
                                [
                                    'AND' => [
                                        'tickets_id_1' => $merge_target_id,
                                        'tickets_id_2' => $id,
                                    ],
                                ],
                                [
                                    'AND' => [
                                        'tickets_id_2' => $merge_target_id,
                                        'tickets_id_1' => $id,
                                    ],
                                ],
                            ],
                        ]);
                    }
                    //Build followup from the original ticket
                    $input = [
                        'itemtype'        => Ticket::class,
                        'items_id'        => $merge_target_id,
                        'content'         => htmlescape($ticket->fields['name']) . "<br /><br />" . $ticket->fields['content'],
                        'users_id'        => $ticket->fields['users_id_recipient'],
                        'date_creation'   => $ticket->fields['date_creation'],
                        'date_mod'        => $ticket->fields['date_mod'],
                        'date'            => $ticket->fields['date_creation'],
                        'sourceitems_id'  => $ticket->getID(),
                        '_disablenotif'   => true,
                    ];
                    if (!$fup->add($input)) {
                        //Cannot add followup. Abort/fail the merge
                        throw new RuntimeException(sprintf(__('Failed to add followup to ticket %d'), $merge_target_id), 1);
                    }
                    if (in_array('ITILFollowup', $p['linktypes'])) {
                        // Copy any followups to the ticket
                        $tomerge = $fup->find([
                            'items_id' => $id,
                            'itemtype' => Ticket::class,
                        ]);
                        foreach ($tomerge as $fup2) {
                            $fup2['items_id'] = $merge_target_id;
                            $fup2['sourceitems_id'] = $id;
                            $fup2['_disablenotif'] = true;
                            unset($fup2['id']);
                            if (!$fup->add($fup2)) {
                                // Cannot add followup. Abort/fail the merge
                                throw new RuntimeException(sprintf(__('Failed to add followup to ticket %d'), $merge_target_id), 1);
                            }
                        }
                    }
                    if (in_array('TicketTask', $p['linktypes'])) {
                        $merge_tmp = ['tickets_id' => $merge_target_id];
                        if (!$task->can(-1, CREATE, $merge_tmp)) {
                            throw new RuntimeException(sprintf(__('Not enough rights to merge tickets %d and %d'), $merge_target_id, $id), 2);
                        }
                        // Copy any tasks to the ticket
                        $tomerge = $task->find([
                            'tickets_id' => $id,
                        ]);
                        foreach ($tomerge as $task2) {
                            $task2['tickets_id'] = $merge_target_id;
                            $task2['sourceitems_id'] = $id;
                            $task2['_disablenotif'] = true;
                            unset($task2['id']);
                            unset($task2['uuid']);
                            if (!$task->add($task2)) {
                                //Cannot add followup. Abort/fail the merge
                                throw new RuntimeException(sprintf(__('Failed to add task to ticket %d'), $merge_target_id), 1);
                            }
                        }
                    }
                    if (in_array('Document', $p['linktypes'])) {
                        if (!$can_add_document) {
                            throw new RuntimeException(sprintf(__('Not enough rights to merge tickets %d and %d'), $merge_target_id, $id), 2);
                        }
                        $tomerge = $document_item->find([
                            'itemtype' => Ticket::class,
                            'items_id' => $id,
                            'NOT' => [
                                'documents_id' => new QuerySubQuery([
                                    'SELECT' => 'documents_id',
                                    'FROM'   => $document_item->getTable(),
                                    'WHERE'  => [
                                        'itemtype' => Ticket::class,
                                        'items_id' => $merge_target_id,
                                    ],
                                ]),
                            ],
                        ]);

                        foreach ($tomerge as $document_item2) {
                            $document_item2['items_id'] = $merge_target_id;
                            unset($document_item2['id']);
                            if (!$document_item->add($document_item2)) {
                                //Cannot add document. Abort/fail the merge
                                throw new RuntimeException(sprintf(__('Failed to add document to ticket %d'), $merge_target_id), 1);
                            }
                        }
                    }
                    if ($p['link_type'] > 0 && $p['link_type'] < 5) {
                        //Add relation (this is parent of merge target)
                        $linkparams = [
                            'link'         => $p['link_type'],
                            'tickets_id_1' => $id,
                            'tickets_id_2' => $merge_target_id,
                        ];
                        if (!$tt->add($linkparams)) {
                            //Cannot link tickets. Abort/fail the merge
                            throw new RuntimeException(sprintf(__('Failed to link tickets %d and %d'), $merge_target_id, $id), 1);
                        }
                    }
                    if (isset($p['append_actors'])) {
                        $tu = new Ticket_User();
                        $existing_users = $tu->find(['tickets_id' => $merge_target_id]);
                        $gt = new Group_Ticket();
                        $existing_groups = $gt->find(['tickets_id' => $merge_target_id]);
                        $st = new Supplier_Ticket();
                        $existing_suppliers = $st->find(['tickets_id' => $merge_target_id]);

                        foreach ($p['append_actors'] as $actor_type) {
                            $users = $tu->find([
                                'tickets_id' => $id,
                                'type' => $actor_type,
                            ]);
                            $groups = $gt->find([
                                'tickets_id' => $id,
                                'type' => $actor_type,
                            ]);
                            $suppliers = $st->find([
                                'tickets_id' => $id,
                                'type' => $actor_type,
                            ]);
                            $users = array_filter($users, function ($user) use ($existing_users) {
                                foreach ($existing_users as $existing_user) {
                                    if (
                                        $existing_user['users_id'] > 0 && $user['users_id'] > 0
                                        && $existing_user['users_id'] === $user['users_id']
                                        && $existing_user['type'] === $user['type']
                                    ) {
                                        // Internal users
                                        return false;
                                    } elseif (
                                        $existing_user['users_id'] == 0 && $user['users_id'] == 0
                                        && $existing_user['alternative_email'] === $user['alternative_email']
                                        && $existing_user['type'] === $user['type']
                                    ) {
                                        // External users
                                        return false;
                                    }
                                }
                                return true;
                            });
                            $groups = array_filter($groups, function ($group) use ($existing_groups) {
                                foreach ($existing_groups as $existing_group) {
                                    if (
                                        $existing_group['groups_id'] === $group['groups_id']
                                        && $existing_group['type'] === $group['type']
                                    ) {
                                        return false;
                                    }
                                }
                                return true;
                            });
                            $suppliers = array_filter($suppliers, function ($supplier) use ($existing_suppliers) {
                                foreach ($existing_suppliers as $existing_supplier) {
                                    if (
                                        $existing_supplier['suppliers_id'] > 0 && $supplier['suppliers_id'] > 0
                                        && $existing_supplier['suppliers_id'] === $supplier['suppliers_id']
                                        && $existing_supplier['type'] === $supplier['type']
                                    ) {
                                        // Internal suppliers
                                        return false;
                                    } elseif (
                                        $existing_supplier['suppliers_id'] == 0 && $supplier['suppliers_id'] == 0
                                        && $existing_supplier['alternative_email'] === $supplier['alternative_email']
                                        && $existing_supplier['type'] === $supplier['type']
                                    ) {
                                        // External suppliers
                                        return false;
                                    }
                                }
                                return true;
                            });
                            foreach ($users as $user) {
                                $user['tickets_id'] = $merge_target_id;
                                $user['_disablenotif'] = true;
                                unset($user['id']);
                                $tu->add($user);
                            }
                            foreach ($groups as $group) {
                                $group['tickets_id'] = $merge_target_id;
                                $group['_disablenotif'] = true;
                                unset($group['id']);
                                $gt->add($group);
                            }
                            foreach ($suppliers as $supplier) {
                                $supplier['tickets_id'] = $merge_target_id;
                                $supplier['_disablenotif'] = true;
                                unset($supplier['id']);
                                $st->add($supplier);
                            }
                        }
                    }
                    //Delete this ticket
                    if (!$ticket->delete(['id' => $id, '_disablenotif' => true])) {
                        throw new RuntimeException(sprintf(__('Failed to delete ticket %d'), $id), 1);
                    }
                    if (!$p['full_transaction']) {
                        $DB->commit();
                    }
                    $status[$id] = 0;
                    Event::log(
                        $merge_target_id,
                        'ticket',
                        4,
                        'tracking',
                        sprintf(
                            __('%s merges ticket %s into %s'),
                            $_SESSION['glpiname'],
                            $id,
                            $merge_target_id
                        )
                    );
                } else {
                    throw new RuntimeException(sprintf(__('Not enough rights to merge tickets %d and %d'), $merge_target_id, $id), 2);
                }
            } catch (RuntimeException $e) {
                if ($e->getCode() < 1 || $e->getCode() > 2) {
                    $status[$id] = 1;
                } else {
                    $status[$id] = $e->getCode();
                }
                Toolbox::logDebug($e->getMessage());
                $DB->rollBack();
                if ($p['full_transaction']) {
                    return false;
                }
            }
        }
        if ($p['full_transaction']) {
            $DB->commit();
        }
        return true;
    }

    /**
     * Get the list of tickets in which the ticket has been merged
     *
     * @param int $id The ID of the ticket
     *
     * @return array The list of tickets that have ticket with ID $id as son
     */
    public static function getMergedTickets(int $id): array
    {
        global $DB;

        //look for merged tickets (only when the source ticket is deleted, i.e. actually merged)
        $merged = [];
        $iterator = $DB->request(
            [
                'FROM' => Ticket_Ticket::getTable(),
                'SELECT' => [Ticket_Ticket::getTable() . '.tickets_id_2'],
                'DISTINCT' => true,
                'INNER JOIN' => [
                    Ticket::getTable() => [
                        'ON' => [
                            Ticket_Ticket::getTable() => 'tickets_id_1',
                            Ticket::getTable()        => 'id',
                        ],
                    ],
                ],
                'WHERE' => [
                    Ticket_Ticket::getTable() . '.tickets_id_1' => $id,
                    Ticket_Ticket::getTable() . '.link'         => Ticket_Ticket::SON_OF,
                    Ticket::getTable() . '.is_deleted'          => 1,
                ],
            ]
        );
        foreach ($iterator as $data) {
            $merged[] = $data['tickets_id_2'];
        }
        return $merged;
    }


    /**
     * Check profiles and detect where criteria from existing rights
     *
     * @return array criteria to apply to an iterator query
     */
    public static function getCriteriaFromProfile()
    {
        if (Session::haveRight(Ticket::$rightname, Ticket::READALL)) {
            return [];
        }

        $users  = false;
        $groups = false;
        $valid  = false;

        $where_profile = [];
        if (Session::haveRight(Ticket::$rightname, Ticket::READMY)) {
            $users = true;
            $where_profile[] = [
                'OR' => [
                    [
                        'tu.users_id' => Session::getLoginUserID(),
                        'OR' => [
                            ['tu.type' => CommonITILActor::REQUESTER],
                            ['tu.type' => CommonITILActor::OBSERVER],
                        ],
                    ],
                    "glpi_tickets.users_id_recipient" => Session::getLoginUserID(),
                ],
            ];
        }

        if (Session::haveRight(Ticket::$rightname, Ticket::READGROUP) && count($_SESSION['glpigroups'])) {
            $groups = true;
            $where_profile[] = [
                'gt.groups_id' => $_SESSION['glpigroups'],
                'OR' => [
                    ['gt.type' => CommonITILActor::REQUESTER],
                    ['gt.type' => CommonITILActor::OBSERVER],
                ],
            ];
        }

        if (Session::haveRight(Ticket::$rightname, Ticket::OWN)) {
            $users = true;
            $where_profile[] = [
                'tu.users_id' => Session::getLoginUserID(),
                'tu.type'     => CommonITILActor::ASSIGN,
            ];
        }

        if (Session::haveRight(Ticket::$rightname, Ticket::READASSIGN)) {
            $users = true;
            $temp = [
                'OR' => [
                    [
                        'tu.users_id' => Session::getLoginUserID(),
                        'tu.type'     => CommonITILActor::ASSIGN,
                    ],
                ],
            ];

            if (count($_SESSION['glpigroups'])) {
                $groups = true;
                $temp['OR'][] = [
                    'gt.groups_id' => $_SESSION['glpigroups'],
                    'gt.type'      => CommonITILActor::ASSIGN,
                ];
            }

            if (Session::haveRight(Ticket::$rightname, Ticket::READNEWTICKET)) {
                $temp['OR'][] = [
                    ['glpi_tickets.status' => CommonITILObject::INCOMING],
                ];
            }

            $where_profile[] = $temp;
        }

        if (
            Session::haveRightsOr(TicketValidation::$rightname, [
                TicketValidation::VALIDATEINCIDENT,
                TicketValidation::VALIDATEREQUEST,
            ])
        ) {
            $valid = true;
            $where_profile[] = TicketValidation::getTargetCriteriaForUser(Session::getLoginUserID());
        }

        // joins needed tables
        $join_profile  = [];
        if ($users) {
            $join_profile['glpi_tickets_users AS tu'] = [
                'ON' => [
                    'tu'           => 'tickets_id',
                    'glpi_tickets' => 'id',
                ],
            ];
        }
        if ($groups) {
            $join_profile['glpi_groups_tickets AS gt'] = [
                'ON' => [
                    'gt'           => 'tickets_id',
                    'glpi_tickets' => 'id',
                ],
            ];
        }
        if ($valid) {
            $join_profile['glpi_ticketvalidations'] = [
                'ON' => [
                    'glpi_ticketvalidations' => 'tickets_id',
                    'glpi_tickets' => 'id',
                ],
            ];
        }

        $criteria = [];
        if (count($where_profile)) {
            $criteria['WHERE'] = [['OR' => $where_profile]];
        }
        if (count($join_profile)) {
            $criteria['LEFT JOIN'] = $join_profile;
        }

        return $criteria;
    }


    public static function getIcon()
    {
        return "ti ti-alert-circle";
    }

    public static function getItemLinkClass(): string
    {
        return Item_Ticket::class;
    }

    public static function getContentTemplatesParametersClassInstance(): CommonITILObjectParameters
    {
        return new TicketParameters();
    }

    public function processRules(int $condition, array &$input, int $entid = -1): void
    {
        if (isset($input['_skip_rules']) && $input['_skip_rules'] !== false) {
            return;
        }

        $initial_requester = isset($input['_users_id_requester']) && !is_array($input['_users_id_requester']) && (int) $input['_users_id_requester'] > 0
            ? $input['_users_id_requester']
            : 0;

        // Business Rules do not override manual SLA and OLA
        $manual_slas_id = [];
        foreach ([SLM::TTR, SLM::TTO] as $slmType) {
            [$dateField, $slaField] = SLA::getFieldNames($slmType);
            if (isset($input[$slaField]) && ($input[$slaField] > 0)) {
                $manual_slas_id[$slmType] = $input[$slaField];
            }
        }

        parent::processRules($condition, $input, $entid);

        if ($condition === RuleCommonITILObject::ONADD) {
            if (
                isset($input['_users_id_requester'])
                && !is_array($input['_users_id_requester'])
                && ($input['_users_id_requester'] != $initial_requester)
            ) {
                // if requester set by rule, clear address from mailcollector
                unset($input['_users_id_requester_notif']);
            }
        }

        // Manage SLA asignment
        // Manual SLA defined : reset due date
        // No manual SLA and due date defined : reset auto SLA
        foreach ([SLM::TTR, SLM::TTO] as $slmType) {
            $this->slaAffect($slmType, $input, $manual_slas_id);
        }
    }

    /**
     * @param class-string<CommonDBTM> $itemtype
     *
     * @return array
     */
    public static function rawSearchOptionsToAdd($itemtype)
    {
        global $CFG_GLPI;

        $options = [];

        if (in_array($itemtype, $CFG_GLPI["ticket_types"])) {
            $options[] = [
                'id'            => 60,
                'table'         => self::getTable(),
                'field'         => "id",
                'datatype'      => "count",
                'name'          => _x('quantity', 'Number of tickets'),
                'forcegroupby'  => true,
                'usehaving'     => true,
                'massiveaction' => false,
                'joinparams'    => [
                    'beforejoin' => [
                        'table' => self::getItemLinkClass()::getTable(),
                        'joinparams' => [
                            'jointype' => 'itemtype_item',
                        ],
                    ],
                    'condition' => getEntitiesRestrictCriteria('NEWTABLE'),
                ],
            ];
        }
        return $options;
    }

    /**
     * @param CommonDBTM $item
     *
     * @return array
     */
    public static function getListForItemRestrict(CommonDBTM $item)
    {
        $restrict = [];

        switch (true) {
            case $item instanceof User:
                $restrict['glpi_tickets_users.users_id'] = $item->getID();
                $restrict['glpi_tickets_users.type'] = CommonITILActor::REQUESTER;
                break;

            case $item instanceof SLA:
                $restrict[] = [
                    'OR' => [
                        'slas_id_tto'  => $item->getID(),
                        'slas_id_ttr'  => $item->getID(),
                    ],
                ];
                break;

            case $item instanceof OLA:
                $restrict['glpi_items_olas.olas_id'] = $item->getID();
                break;

            case $item instanceof Supplier:
                $restrict['glpi_suppliers_tickets.suppliers_id'] = $item->getID();
                $restrict['glpi_suppliers_tickets.type'] = CommonITILActor::ASSIGN;
                break;

            case $item instanceof Group:
                if ($item->haveChildren()) {
                    $tree = Session::getSavedOption(self::class, 'tree', 0);
                } else {
                    $tree = 0;
                }
                $restrict['glpi_groups_tickets.groups_id'] = ($tree ? getSonsOf('glpi_groups', $item->getID()) : $item->getID());
                $restrict['glpi_groups_tickets.type'] = CommonITILActor::REQUESTER;
                break;

            default:
                $restrict['glpi_items_tickets.items_id'] = $item->getID();
                $restrict['glpi_items_tickets.itemtype'] = $item::class;
                // you can only see your tickets
                if (!Session::haveRight(self::$rightname, self::READALL)) {
                    $or = [
                        'glpi_tickets.users_id_recipient'   => Session::getLoginUserID(),
                        [
                            'AND' => [
                                'glpi_tickets_users.tickets_id'  => new QueryExpression('glpi_tickets.id'),
                                'glpi_tickets_users.users_id'    => Session::getLoginUserID(),
                            ],
                        ],
                    ];
                    if (Session::haveRightsOr(TicketValidation::$rightname, [TicketValidation::VALIDATEINCIDENT, TicketValidation::VALIDATEREQUEST])) {
                        $or[] = [
                            'AND' => [
                                'glpi_ticketvalidations.tickets_id'        => new QueryExpression('glpi_tickets.id'),
                                'glpi_ticketvalidations.itemtype_target'   => User::class,
                                'glpi_ticketvalidations.items_id_target' => Session::getLoginUserID(),
                            ],
                        ];
                    }
                    if (count($_SESSION['glpigroups'])) {
                        $or['glpi_groups_tickets.groups_id'] = $_SESSION['glpigroups'];
                    }
                    $restrict[] = ['OR' => $or];
                }
        }

        return $restrict;
    }

    /**
     * Ticket Olas data from database if exists or an empty array
     *
     * Get currently associated Ola from database
     * Data from ola + item_ola + custom data
     *
     * @return array<ItemOlaData>
     */
    public function getOlasData(): array
    {
        return $this->isNewItem()
            ? []
            : (new Item_Ola())->getDataFromDBForTicket($this);
    }

    /**
     * Olas data from form input
     *
     * Unlike getOlasData(), it relies on $this->fields['_olas_id'] field because the field could be filled by a template.
     *
     * @return array<ItemOlaData>
     *
     * @used-by templates/components/itilobject/service_levels.html.twig
     */
    public function getOlasDataFromField(): array
    {
        return (new Item_Ola())->getDataFromOlasIdsForTicket($this, $this->fields['_olas_id'] ?? []);
    }

    /**
     * @return array<ItemOlaData>
     */
    public function getOlasTTOData(): array
    {
        return array_values(array_filter($this->getOlasData(), fn(array $ola) => $ola['type'] === SLM::TTO));
    }

    /**
     * @return array<ItemOlaData>
     */
    public function getOlasTTRData(): array
    {
        return array_values(array_filter($this->getOlasData(), fn(array $ola) => $ola['type'] === SLM::TTR));
    }

    /**
     * Ticket slas
     *
     * Slas linked using slas_id_ttr and slas_id_tto
     * Fields of Sla table + fields added below ('due_time', 'class', 'item', 'nextaction', 'level')
     *
     * used in template templates/components/itilobject/service_levels.html.twig
     *
     * @return array<array{id: int, name: string, entities_id: int, is_recursive: int, type: 0|1, comment: string, number_time: int, use_ticket_calendar: int, calendars_id: int, date_mod: string, definition_time: string, end_of_working_day: int, date_creation: string, slms_id: int, due_time: string, class: string, item: Ticket, nextaction: false|OlaLevel_Ticket|SlaLevel_Ticket, level: false|LevelAgreementLevel}>
     */
    public function getSlasData(): array
    {
        $slas = [];

        $ttr = new SLA();
        if ($ttr->getFromDB($this->fields['slas_id_ttr'])) {
            $sla = $ttr->fields;

            $sla['due_time'] = $this->fields['time_to_resolve'];
            $sla['class'] = $ttr::class; // SLA::class
            $sla['item'] = $this; // object, not just fields, functions used in template
            $sla['nextaction'] = $ttr->getNextActionForTicket($this, $sla['type']);
            $sla['level'] = $ttr->getLevelFromAction($sla['nextaction']);

            $slas[] = $sla;
        }

        $tto = new SLA();
        if ($tto->getFromDB($this->fields['slas_id_tto'])) {
            $sla = $tto->fields;
            $sla['due_time'] = $this->fields['time_to_own'];
            $sla['class'] = $tto::class;
            $sla['item'] = $this; // object, not just fields, functions used in template
            $sla['nextaction'] = $tto->getNextActionForTicket($this, $sla['type']);
            $sla['level'] = $tto->getLevelFromAction($sla['nextaction']);

            $slas[] = $sla;
        }

        return $slas;
    }

    private function updateOlaAssociations(bool $on_ticket_creation): void
    {
        // handle _olas_id fiels only if _la_update is set
        if (!isset($this->input['_la_update'])) {
            return;
        }
        // input['_olas_id'] must be an array if defined
        if (isset($this->input['_olas_id']) && !is_array($this->input['_olas_id'])) {
            throw new InvalidArgumentException('Input "_olas_id" must be an array.');
        }

        $request_olas_ids = $this->input['_olas_id'] ?? [];
        $current_olas_ids = array_column($this->getOlasData(), 'olas_id');

        $items_ola = new Item_Ola();
        // remove olas no more associated unless _la_append field is set
        $removed_olas_ids = array_diff($current_olas_ids, $request_olas_ids);
        if (isset($this->input['_la_append']) && $this->input['_la_append'] === true) {
            // do not remove olas, just add new ones
            $removed_olas_ids = [];
        }
        foreach ($removed_olas_ids as $olas_id) {
            // find item_ola id
            $items_ola->getFromDBByCrit([
                'items_id' => $this->getID(),
                'itemtype' => static::class,
                'olas_id'  => $olas_id,
            ]);

            if (!$items_ola->delete(['id' => $items_ola->getID()])) {
                throw new Exception("Failed to dissociate OLA #$olas_id from ticket #{$this->getID()}");
            }
            (new OlaLevel_Ticket())->deleteByCriteria($this->getOlaLevelsToDoCriteria((int) $olas_id));
        }

        // add new olas
        // deduplicate ola (but not completed)
        $toadd_olas_ids = Item_Ola::filterInputOlas(static::class, $this->getID(), $request_olas_ids);

        $items_ola = new Item_Ola();
        foreach ($toadd_olas_ids as $olas_id) {
            $ola = new OLA();
            $ola->getFromDB($olas_id);
            // insert in association table items_ola
            $ola_start_time = $on_ticket_creation ? $this->fields['date'] : Session::getCurrentTime();
            if (
                !$items_ola->add([
                    'items_id' => $this->getID(),
                    'itemtype' => static::class,
                    'olas_id' => $ola->getID(),
                    'ola_type' => $ola->fields['type'],
                    // on creation, use date from ticket creation, on update use current time
                    'start_time' => $ola_start_time,
                    'waiting_start' => $this->fields['status'] === CommonITILObject::WAITING ? $ola_start_time : null,
                ])
            ) {
                throw new Exception("Failed to associate OLA #$olas_id to ticket #{$this->getID()}");
            }
            // levels of the other OLAs are rescheduled by Ticket::recomputeOlas(), once their dates are updated
            $this->manageOlaLevel($olas_id, true);
        }
    }

    /**
     * Update Ola data + Manage OLA level
     *
     * @param int[] $new_assigned_groups
     * @param int[] $new_assigned_users
     */
    private function recomputeOlas(array $new_assigned_groups = [], array $new_assigned_users = []): void
    {
        // recompute all OLA for this ticket, todo levels are rescheduled in Item_Ola::compute()
        $olas = $this->getOlasData();
        foreach ($olas as $ola) {
            if (isset($ola['items_olas_id'])) {
                Item_Ola::compute($this, (int) $ola['olas_id'], (int) $ola['items_olas_id']);
            }
        }
    }

    /**
     * Modify input for Ola to allow backward compatibility
     *
     * olas_id_tto, olas_id_ttr fields are not used anymore
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function transformOlasInputForBackwardCompatibility(array $input): array
    {
        // no old/deprecated fields, return array unchanged
        if (!isset($input['olas_id_tto']) && !isset($input['olas_id_ttr'])) {
            return $input;
        }

        // old and new fields set at the same time. (by a plugin not up to date)
        // preserve previous behavior : replace olas set by legacy fields & ignore olas set by new field (_input['_olas_id'])
        $input['_olas_id'] = [];
        $input['_la_update'] = true;

        // remove old fields and add new fields
        if (isset($input['olas_id_tto'])) {
            Toolbox::deprecated('Passing `olas_id_tto` input to ticket is deprecated.'
                . ' Use `_olas_id` (array) + `_la_update` instead.', version: "12.0");
            $input['_olas_id'][] = $input['olas_id_tto'];
            unset($input['olas_id_tto']);
        }
        if (isset($input['olas_id_ttr'])) {
            Toolbox::deprecated('Passing `olas_id_ttr` input to ticket is deprecated.'
                . ' Use `_olas_id` (array) + `_la_update` instead.', version: "12.0");
            $input['_olas_id'][] = $input['olas_id_ttr'];
            unset($input['olas_id_ttr']);
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function failsWithOlaRemovedFields(array $input): void
    {
        $ola_removed_inputs = ['ola_tto_begin_date', 'ola_ttr_begin_date', 'internal_time_to_resolve', 'internal_time_to_own', 'olalevels_id_ttr'];
        if (!array_intersect($ola_removed_inputs, array_keys($input))) {
            return;
        }

        $deprecated_fields = [];
        foreach ($ola_removed_inputs as $ola_removed_input) {
            if (isset($input[$ola_removed_input])) {
                $deprecated_fields[] = $ola_removed_input;
            }
        }

        if ($deprecated_fields !== []) {
            throw new RuntimeException('Input fields "' . implode('", "', $deprecated_fields) . '" are not used anymore, Ola are only associated now, use "_olas_id" please update your code. see Ticket.php docbloc.');
        }
    }
}
