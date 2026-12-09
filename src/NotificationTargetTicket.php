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

/**
 * NotificationTargetTicket Class
 *
 * @extends NotificationTargetCommonITILObject<Ticket>
 */
class NotificationTargetTicket extends NotificationTargetCommonITILObject
{
    public const HEADERTAG = '=-=-=-=';
    public const FOOTERTAG = '=_=_=_=';

    #[Override]
    public function validateSendTo($event, array $infos, $notify_me = false, $emitter = null): bool
    {
        // Always send notification for satisfaction : if send on ticket closure
        // Always send notification for new ticket
        if (in_array($event, ['satisfaction', 'new'])) {
            return true;
        }

        return parent::validateSendTo($event, $infos, $notify_me, $emitter);
    }

    #[Override]
    public function getSubjectPrefix($event = '')
    {
        if ($event != 'alertnotclosed') {
            $perso_tag = trim(Entity::getUsedConfig(
                'notification_subject_tag',
                $this->getEntity(),
                '',
                ''
            ));

            if (empty($perso_tag)) {
                $perso_tag = 'GLPI';
            }
            return sprintf("[$perso_tag #%07d] ", $this->obj->getID());
        }
        return parent::getSubjectPrefix();
    }

    #[Override]
    public function getContentHeader()
    {

        if (
            $this->getMode() == Notification_NotificationTemplate::MODE_MAIL
            && MailCollector::countActiveCollectors()
            && $this->allowResponse()
        ) {
            return self::HEADERTAG . ' ' . __('To answer by email, write above this line') . ' '
                . self::HEADERTAG;
        }

        return '';
    }

    #[Override]
    public function getContentFooter()
    {

        if (
            $this->getMode() == Notification_NotificationTemplate::MODE_MAIL
            && MailCollector::countActiveCollectors()
            && $this->allowResponse()
        ) {
            return self::FOOTERTAG . ' ' . __('To answer by email, write under this line') . ' '
                . self::FOOTERTAG;
        }

        return '';
    }

    #[Override]
    public function getObjectItem($event = '')
    {
        if ($this->obj && isset($this->obj->fields['id']) && !empty($this->obj->fields['id'])) {
            $item_ticket = new Item_Ticket();
            $data = $item_ticket->find(['tickets_id' => $this->obj->fields['id']]);
            foreach ($data as $val) {
                if (
                    ($val['itemtype'] != NOT_AVAILABLE)
                    && ($val['itemtype'] != '')
                    && ($item = getItemForItemtype($val['itemtype']))
                ) {
                    $item->getFromDB($val['items_id']);
                    $this->target_object[] = $item;
                }
            }
        }
    }

    #[Override]
    public function getEvents()
    {

        $events = ['new'               => __('New ticket'),
            'update'            => __('Update of a ticket'),
            'solved'            => __('Ticket solved'),
            'rejectsolution'    => __('Solution rejected'),
            'validation'        => __('Approval request'),
            'validation_answer' => __('Approval request answer'),
            'validation_reminder' => __('Approval reminder'),
            'closed'            => __('Closing of the ticket'),
            'delete'            => __('Deletion of a ticket'),
            'alertnotclosed'    => __('Not solved tickets'),
            'recall'            => __('Automatic reminders of SLAs'),
            'recall_ola'        => __('Automatic reminders of OLAs'),
            'satisfaction'      => __('Satisfaction survey'),
            'replysatisfaction' => __('Satisfaction survey answer'),
        ];

        $events = array_merge($events, parent::getEvents());
        asort($events);
        return $events;
    }

    #[Override]
    public function addAdditionalTargets($event = '')
    {
        parent::addAdditionalTargets($event);

        if ($event === 'user_mention') {
            return;
        }

        $this->addTarget(
            Notification::CONTRACT_TECH_IN_CHARGE,
            sprintf(__('Technician in charge of the %s'), Contract::getTypeName(1))
        );
        $this->addTarget(
            Notification::CONTRACT_TECH_GROUP_IN_CHARGE,
            sprintf(__('Group in charge of the %s'), Contract::getTypeName(1))
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     */
    #[Override]
    public function addSpecificTargets($data, $options)
    {
        if ($data['type'] == Notification::USER_TYPE) {
            switch ($data['items_id']) {
                case Notification::CONTRACT_TECH_IN_CHARGE:
                    $this->addContractTechnicianInCharge();
                    return;

                case Notification::CONTRACT_TECH_GROUP_IN_CHARGE:
                    foreach ($this->getLinkedContractsFieldValues('groups_id_tech') as $group_id) {
                        $this->addForGroup(0, $group_id);
                    }
                    return;
            }
        }

        parent::addSpecificTargets($data, $options);
    }

    /**
     * Add technicians in charge of the contracts linked to the ticket.
     */
    private function addContractTechnicianInCharge(): void
    {
        global $DB;

        $users_ids = $this->getLinkedContractsFieldValues('users_id_tech');
        if ($users_ids === []) {
            return;
        }

        $criteria = $this->getDistinctUserCriteria() + $this->getProfileJoinCriteria();
        $criteria['FROM'] = User::getTable();
        $criteria['WHERE'][User::getTable() . '.id'] = $users_ids;
        foreach ($DB->request($criteria) as $data) {
            $this->addToRecipientsList($data);
        }
    }

    /**
     * Get the non-empty values of a foreign key field of the contracts linked to the ticket.
     *
     * @return int[]
     */
    private function getLinkedContractsFieldValues(string $field): array
    {
        global $DB;

        if (!$this->obj instanceof Ticket || $this->obj->isNewItem()) {
            return [];
        }

        $iterator = $DB->request([
            'SELECT'     => [Contract::getTable() . '.' . $field],
            'DISTINCT'   => true,
            'FROM'       => Contract::getTable(),
            'INNER JOIN' => [
                Ticket_Contract::getTable() => [
                    'ON' => [
                        Ticket_Contract::getTable() => 'contracts_id',
                        Contract::getTable()        => 'id',
                    ],
                ],
            ],
            'WHERE'      => [
                Ticket_Contract::getTable() . '.tickets_id' => $this->obj->getID(),
                Contract::getTable() . '.' . $field         => ['>', 0],
            ],
        ]);

        return array_map(static fn($row): int => (int) $row[$field], iterator_to_array($iterator, false));
    }

    #[Override]
    public function getDataForObject(CommonITILObject $item, array $options, $simple = false)
    {
        // Common ITIL data
        $data = parent::getDataForObject($item, $options, $simple);

        $data['##ticket.content##'] = $data['##ticket.description##'];

        // Specific data
        $anchor = null;
        if (isset($options['validation_id']) && $options['validation_id']) {
            $anchor = "TicketValidation_" . $options['validation_id'];
        }

        $data['##ticket.urlvalidation##']
                        = $this->formatURL(
                            $options['additionnaloption']['usertype'],
                            "ticket_" . $item->getID() . '_Ticket$main',
                            $anchor
                        );
        $data['##ticket.globalvalidation##']
                        = TicketValidation::getStatus($item->fields['global_validation']);
        $data['##ticket.type##']
                        = Ticket::getTicketTypeName($item->fields['type']);
        $data['##ticket.requesttype##'] = '';
        if ($requesttype_id = $item->fields['requesttypes_id']) {
            $data['##ticket.requesttype##'] = Dropdown::getDropdownName('glpi_requesttypes', $requesttype_id);
        }

        $autoclose_value  = Entity::getUsedConfig(
            'autoclose_delay',
            $this->getEntity(),
            '',
            Entity::CONFIG_NEVER
        );

        $data['##ticket.autoclose##']             = __('Never');
        $data['##lang.ticket.autoclosewarning##'] = "";
        if ($autoclose_value > 0) {
            $data['##ticket.autoclose##'] = $autoclose_value;
            $data['##lang.ticket.autoclosewarning##']
                     //TRANS: %s is the number of days before auto closing
              = sprintf(
                  _n(
                      'Without a reply, the ticket will be automatically closed after %s day',
                      'Without a reply, the ticket will be automatically closed after %s days',
                      $autoclose_value
                  ),
                  $autoclose_value
              );
        }

        $data['##ticket.sla_tto##'] = '';
        if ($item->fields['slas_id_tto']) {
            $data['##ticket.sla_tto##'] = Dropdown::getDropdownName(
                'glpi_slas',
                $item->fields['slas_id_tto']
            );
        }
        $data['##ticket.sla_ttr##'] = '';
        if ($item->fields['slas_id_ttr']) {
            $data['##ticket.sla_ttr##'] = Dropdown::getDropdownName(
                'glpi_slas',
                $item->fields['slas_id_ttr']
            );
        }
        $data['##ticket.sla##'] = $data['##ticket.sla_ttr##'];

        // OLA data
        $data['ola_tto'] = [];
        $olas_tto = $item->getOlasTTOData();

        $data['ola_ttr'] = [];
        $olas_ttr = $item->getOlasTTRData();

        // backward compatibility ola_tto/ttr
        // ticket.ola_tto & ticket.ola_ttr field are replaced by an array of OLA data, see below
        $data['##ticket.ola_tto##'] = '';
        if (isset($item->fields['olas_id_tto']) && is_numeric($item->fields['olas_id_tto'])) {
            $data['##ticket.ola_tto##'] = Dropdown::getDropdownName(
                'glpi_olas',
                $item->fields['olas_id_tto']
            );
        }
        $data['##ticket.ola_ttr##'] = '';
        if (isset($item->fields['olas_id_ttr']) && is_numeric($item->fields['olas_id_ttr'])) {
            $data['##ticket.ola_ttr##'] = Dropdown::getDropdownName(
                'glpi_olas',
                $item->fields['olas_id_ttr']
            );
        }
        $_separator = ' / ';
        $_fn_remove_last_separator = static function ($ola_names) use ($_separator) {
            if (str_ends_with($ola_names, $_separator)) {
                return substr($ola_names, 0, -strlen($_separator));
            }
            return $ola_names;
        };

        // OLA TTO/TTR data - new version (multiple OLA per ticket)
        foreach ($olas_tto as $ola_tto) {
            $tmp['##ticket.ola_tto.name##'] = $ola_tto['name'];
            $tmp['##ticket.ola_tto.comment##'] = $ola_tto['comment'];
            $tmp['##ticket.ola_tto.group##'] = $ola_tto['group_name'];
            $tmp['##ticket.ola_tto.start_time##'] = $ola_tto['start_time'];
            $tmp['##ticket.ola_tto.due_time##'] = $ola_tto['due_time'];
            $tmp['##ticket.ola_tto.end_time##'] = $ola_tto['end_time'];
            $tmp['##ticket.ola_tto.waiting_time##'] = $ola_tto['waiting_time'];

            // backward compatibility
            $data['##ticket.ola_tto##'] .= $ola_tto['name'] . $_separator;
            // new format
            $data['ola_tto'][] = $tmp;

        }
        $data['##ticket.ola_tto##'] = $_fn_remove_last_separator($data['##ticket.ola_tto##']);

        foreach ($olas_ttr as $ola_ttr) {
            $tmp['##ticket.ola_ttr.name##'] = $ola_ttr['name'];
            $tmp['##ticket.ola_ttr.comment##'] = $ola_ttr['comment'];
            $tmp['##ticket.ola_ttr.group##'] = $ola_ttr['group_name'];
            $tmp['##ticket.ola_ttr.start_time##'] = $ola_ttr['start_time'];
            $tmp['##ticket.ola_ttr.due_time##'] = $ola_ttr['due_time'];
            $tmp['##ticket.ola_ttr.end_time##'] = $ola_ttr['end_time'];
            $tmp['##ticket.ola_ttr.waiting_time##'] = $ola_ttr['waiting_time'];

            // backward compatibility
            $data['##ticket.ola_ttr##'] .= $ola_ttr['name'] . $_separator;

            $data['ola_ttr'][] = $tmp;
        }
        $data['##ticket.ola_ttr##'] = $_fn_remove_last_separator($data['##ticket.ola_ttr##']);

        $data['##ticket.location##'] = '';
        if ($item->fields['locations_id']) {
            $data['##ticket.location##'] = Dropdown::getDropdownName(
                'glpi_locations',
                $item->fields['locations_id']
            );
            $locations = new Location();
            if ($locations->getFromDB($item->fields['locations_id'])) {
                $data['##ticket.location.comment##'] = $locations->getField('comment');
                $data['##ticket.location.room##'] = $locations->getField('room');
                $data['##ticket.location.building##'] = $locations->getField('building');
                $data['##ticket.location.latitude##'] = $locations->getField('latitude');
                $data['##ticket.location.longitude##'] = $locations->getField('longitude');
                $data['##ticket.location.altitude##'] = $locations->getField('altitude');
                $data['##ticket.location.address##'] = $locations->getField('address');
                $data['##ticket.location.postcode##'] = $locations->getField('postcode');
                $data['##ticket.location.town##'] = $locations->getField('town');
                $data['##ticket.location.state##'] = $locations->getField('state');
                $data['##ticket.location.country##'] = $locations->getField('country');
            }
        }

        // is ticket deleted
        $data['##ticket.isdeleted##'] = Dropdown::getYesNo($item->isDeleted());

        //Tags associated with the object linked to the ticket
        $data['##ticket.itemtype##']                 = '';
        $data['##ticket.item.name##']                = '';
        $data['##ticket.item.serial##']              = '';
        $data['##ticket.item.otherserial##']         = '';
        $data['##ticket.item.location##']            = '';
        $data['##ticket.item.locationcomment##']     = '';
        $data['##ticket.item.locationroom##']        = '';
        $data['##ticket.item.locationbuilding##']    = '';
        $data['##ticket.item.locationlatitude##']    = '';
        $data['##ticket.item.locationlongitude##']   = '';
        $data['##ticket.item.locationaltitude##']    = '';
        $data['##ticket.item.locationaddress##']     = '';
        $data['##ticket.item.locationpostcode##']    = '';
        $data['##ticket.item.locationtown##']        = '';
        $data['##ticket.item.locationstate##']       = '';
        $data['##ticket.item.locationcountry##']     = '';
        $data['##ticket.item.contact##']             = '';
        $data['##ticket.item.contactnumber##']       = '';
        $data['##ticket.item.user##']                = '';
        $data['##ticket.item.group##']               = '';
        $data['##ticket.item.model##']               = '';

        $item_ticket = new Item_Ticket();
        $items = $item_ticket->find(['tickets_id' => $item->getID()]);
        $data['items'] = [];
        if (count($items)) {
            foreach ($items as $val) {
                if (
                    isset($val['itemtype'])
                    && ($hardware = getItemForItemtype($val['itemtype']))
                    && isset($val["items_id"])
                    && $hardware->getFromDB($val["items_id"])
                ) {
                    $tmp = [];

                    //Object type
                    $tmp['##ticket.itemtype##']  = $hardware->getTypeName();

                    //Object name
                    $tmp['##ticket.item.name##'] = $hardware->getField('name');

                    //Object serial
                    if ($hardware->isField('serial')) {
                        $tmp['##ticket.item.serial##'] = $hardware->getField('serial');
                    }

                    //Object contact
                    if ($hardware->isField('contact')) {
                        $tmp['##ticket.item.contact##'] = $hardware->getField('contact');
                    }

                    //Object contact num
                    if ($hardware->isField('contact_num')) {
                        $tmp['##ticket.item.contactnumber##'] = $hardware->getField('contact_num');
                    }

                    //Object otherserial
                    if ($hardware->isField('otherserial')) {
                        $tmp['##ticket.item.otherserial##'] = $hardware->getField('otherserial');
                    }

                    //Object location
                    if ($hardware->isField('locations_id')) {
                        $tmp['##ticket.item.location##'] = '';
                        if ($h_locations_id = $hardware->fields['locations_id']) {
                            $tmp['##ticket.item.location##'] = Dropdown::getDropdownName('glpi_locations', $h_locations_id);
                        }
                        $locations = new Location();
                        if ($locations->getFromDB($h_locations_id)) {
                            $data['##ticket.item.locationcomment##'] = $locations->getField('comment');
                            $data['##ticket.item.locationroom##'] = $locations->getField('room');
                            $data['##ticket.item.locationbuilding##'] = $locations->getField('building');
                            $data['##ticket.item.locationlatitude##'] = $locations->getField('latitude');
                            $data['##ticket.item.locationlongitude##'] = $locations->getField('longitude');
                            $data['##ticket.item.locationaltitude##'] = $locations->getField('altitude');
                            $data['##ticket.item.locationaddress##'] = $locations->getField('address');
                            $data['##ticket.item.locationpostcode##'] = $locations->getField('postcode');
                            $data['##ticket.item.locationtown##'] = $locations->getField('town');
                            $data['##ticket.item.locationstate##'] = $locations->getField('state');
                            $data['##ticket.item.locationcountry##'] = $locations->getField('country');
                        }
                    }

                    //Object user
                    if ($hardware->isField('users_id')) {
                        $tmp['##ticket.item.user##'] = '';
                        $user_tmp = new User();
                        if ($user_tmp->getFromDB($hardware->fields['users_id'])) {
                            $tmp['##ticket.item.user##'] = $user_tmp->getName();
                        }
                    }

                    //Object group
                    if ($hardware->isField('groups_id')) {
                        $tmp['##ticket.item.group##'] = '';
                        if ($h_group_id = $hardware->fields['groups_id']) {
                            $tmp['##ticket.item.group##'] = Dropdown::getDropdownName('glpi_groups', $h_group_id);
                        }
                    }

                    $modeltable = getSingular($hardware->getTable()) . "models";
                    $modelfield = getForeignKeyFieldForTable($modeltable);

                    if ($hardware->isField($modelfield)) {
                        $tmp['##ticket.item.model##'] = '';
                        if ($h_model_id = $hardware->fields[$modelfield]) {
                            $tmp['##ticket.item.model##'] = Dropdown::getDropdownName($modeltable, $h_model_id);
                        }
                    }

                    $data['items'][] = $tmp;
                }
            }
        }

        $data['##ticket.numberofitems##'] = count($data['items']);

        // Get followups, log, validation
        if (!$simple) {
            $restrict          = ['tickets_id' => $item->getID()];
            $problems          = getAllDataFromTable('glpi_problems_tickets', $restrict);
            $data['problems'] = [];
            if (count($problems)) {
                $problem = new Problem();
                foreach ($problems as $row) {
                    if ($problem->getFromDB($row['problems_id'])) {
                        $tmp = [];

                        $tmp['##problem.id##']
                                 = $row['problems_id'];
                        $tmp['##problem.date##']
                                 = Html::convDateTime($problem->fields['date']);
                        $tmp['##problem.title##']
                                 = $problem->getField('name');
                        $tmp['##problem.url##']
                                 = $this->formatURL(
                                     $options['additionnaloption']['usertype'],
                                     "problem_" . $row['problems_id']
                                 );
                        $tmp['##problem.content##']
                                = $problem->getField('content');

                        $data['problems'][] = $tmp;
                    }
                }
            }

            $data['##ticket.numberofproblems##'] = count($data['problems']);

            $changes          = getAllDataFromTable('glpi_changes_tickets', $restrict);
            $data['changes'] = [];
            if (count($changes)) {
                $change = new Change();
                foreach ($changes as $row) {
                    if ($change->getFromDB($row['changes_id'])) {
                        $tmp = [];

                        $tmp['##change.id##']
                                 = $row['changes_id'];
                        $tmp['##change.date##']
                                 = Html::convDateTime($change->fields['date']);
                        $tmp['##change.title##']
                                 = $change->getField('name');
                        $tmp['##change.url##']
                                 = $this->formatURL(
                                     $options['additionnaloption']['usertype'],
                                     "change_" . $row['changes_id']
                                 );
                        $tmp['##change.content##']
                                = $change->getField('content');

                        $data['changes'][] = $tmp;
                    }
                }
            }

            $data['##ticket.numberofchanges##'] = count($data['changes']);

            // Approbation of solution
            $solution_restrict = [
                'itemtype' => Ticket::class,
                'items_id' => $item->getID(),
            ];
            $replysolved = getAllDataFromTable(
                'glpi_itilfollowups',
                [
                    'WHERE'  => $solution_restrict,
                    'ORDER'  => ['date_mod DESC', 'id ASC'],
                ]
            );
            $current = current($replysolved);
            $data['##ticket.solution.approval.description##'] = $current ? $current['content'] : '';
            $data['##ticket.solution.approval.date##']        = $current ? Html::convDateTime($current['date']) : '';
            $data['##ticket.solution.approval.author##']      = $current ? getUserName($current['users_id']) : '';

            //Validation infos
            $restrict = ['tickets_id' => $item->getID()];

            if (isset($options['validation_id']) && $options['validation_id']) {
                $restrict['glpi_ticketvalidations.id'] = $options['validation_id'];
            }

            $validations = getAllDataFromTable(
                'glpi_ticketvalidations',
                [
                    'WHERE'  => $restrict,
                    'ORDER'  => ['submission_date DESC', 'id ASC'],
                ]
            );
            $data['validations'] = [];
            foreach ($validations as $validation) {
                $tmp = [];
                $tmp['##validation.submission.title##'] = sprintf(
                    __('An approval request has been submitted by %s'),
                    getUserName($validation['users_id'])
                );
                $tmp['##validation.answer.title##'] = sprintf(
                    __('An answer to an approval request was produced by %s'),
                    getUserName($validation['users_id_validate'])
                );
                $tmp['##validation.author##'] = getUserName($validation['users_id']);
                $tmp['##validation.status##'] = TicketValidation::getStatus($validation['status']);
                $tmp['##validation.storestatus##'] = $validation['status'];
                $tmp['##validation.submissiondate##'] = Html::convDateTime($validation['submission_date']);
                $tmp['##validation.commentsubmission##'] = $validation['comment_submission'];

                $itemtype_target = $validation['itemtype_target'];
                $items_id_target = $validation['items_id_target'];
                /** @var CommonDBTM $validation_target */
                $validation_target = getItemForItemtype($itemtype_target);
                $validation_target->getFromDB($items_id_target);
                $validation_target_name = ($itemtype_target === 'User') ? getUserName($items_id_target) : $validation_target->getName();
                $tmp['##validation.validator_target_type##'] = $itemtype_target::getTypeName(1);
                $tmp['##validation.validator_target##'] = $validation_target_name;
                $tmp['##validation.validationdate##'] = Html::convDateTime($validation['validation_date']);
                $tmp['##validation.validator##'] = getUserName($validation['users_id_validate']);
                $tmp['##validation.commentvalidation##'] = $validation['comment_validation'];

                $data['validations'][] = $tmp;
            }

            // linked project tasks
            $data['linkedprojecttasks'] = [];
            $project_task_ticket = new ProjectTask_Ticket();
            $linked_project_tasks = $project_task_ticket->find(['tickets_id' => $item->getField('id')]);
            foreach ($linked_project_tasks as $linked_project_task) {
                $project_task = new ProjectTask();
                if ($project_task->getFromDB($linked_project_task['projecttasks_id'])) {
                    $data['linkedprojecttasks'][] = [
                        '##linkedprojecttask.id##'      => $linked_project_task['projecttasks_id'],
                        '##linkedprojecttask.url##'     => $this->formatURL(
                            $options['additionnaloption']['usertype'],
                            'projecttask_' . $linked_project_task['projecttasks_id']
                        ),
                        '##linkedprojecttask.name##'   => $project_task->getField('name'),
                        '##linkedprojecttask.content##' => $project_task->getField('content'),
                        '##linkedprojecttask.planstartdate##' => Html::convDateTime($project_task->getField('plan_start_date')),
                        '##linkedprojecttask.planenddate##' => Html::convDateTime($project_task->getField('plan_end_date')),
                        '##linkedprojecttask.realstartdate##' => Html::convDateTime($project_task->getField('real_start_date')),
                        '##linkedprojecttask.realenddate##' => Html::convDateTime($project_task->getField('real_end_date')),
                    ];
                }
            }
            $data['##ticket.numberoflinkedprojecttasks##'] = count($data['linkedprojecttasks']);
        }

        $data['##ticket.externalid##'] = $item->fields['externalid'];

        return $data;
    }

    #[Override]
    public function getTags()
    {

        parent::getTags();

        //Locales
        $tags = ['ticket.type'                  => _n('Type', 'Types', 1),
            'ticket.sla'                   => __('SLA'),
            'ticket.sla_tto'               => sprintf(
                __('%1$s / %2$s'),
                __('SLA'),
                __('Time to own')
            ),
            'ticket.sla_ttr'               => sprintf(
                __('%1$s / %2$s'),
                __('SLA'),
                __('Time to resolve')
            ),

            'ticket.ola_tto.name'                  => __('OLA name'),
            'ticket.ola_tto.comment'               => __('OLA comment'),
            'ticket.ola_tto.group'                 => __('Group assigned to OLA'),
            'ticket.ola_tto.start_time'            => __('OLA start time'),
            'ticket.ola_tto.due_time'              => __('OLA due time'),
            'ticket.ola_tto.end_time'              => __('OLA end time'),
            'ticket.ola_tto.waiting_time'          => __('OLA waiting duration'),

            'ticket.ola_ttr.name'                  => __('OLA name'),
            'ticket.ola_ttr.comment'               => __('OLA comment'),
            'ticket.ola_ttr.group'                 => __('Group assigned to OLA'),
            'ticket.ola_ttr.start_time'            => __('OLA start time'),
            'ticket.ola_ttr.due_time'              => __('OLA due time'),
            'ticket.ola_ttr.end_time'              => __('OLA end time'),
            'ticket.ola_ttr.waiting_time'          => __('OLA waiting duration'),

            'ticket.externalid'            => __('External ID'),
            'ticket.requesttype'           => RequestType::getTypeName(1),
            'ticket.itemtype'              => __('Item type'),
            'ticket.item.name'             => _n('Associated item', 'Associated items', 1),
            'ticket.item.serial'           => __('Serial number'),
            'ticket.item.otherserial'      => __('Inventory number'),
            'ticket.item.location'         => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Location name')
            ),
            'ticket.item.locationcomment'  => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Location comments')
            ),
            'ticket.item.locationroom'     => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Room number')
            ),
            'ticket.item.locationbuilding' => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Building number')
            ),
            'ticket.item.locationlatitude' => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Latitude')
            ),
            'ticket.item.locationlongitude' => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Longitude')
            ),
            'ticket.item.locationaltitude' => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Altitude')
            ),
            'ticket.item.locationaddress'  => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Address')
            ),
            'ticket.item.locationpostcode' => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Postal code')
            ),
            'ticket.item.locationtown'     => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Town')
            ),
            'ticket.item.locationstate'    => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                _x('location', 'State')
            ),
            'ticket.item.locationcountry'  => sprintf(
                __('%1$s: %2$s'),
                _n('Associated element', 'Associated elements', Session::getPluralNumber()),
                __('Country')
            ),
            'ticket.item.model'            => _n('Model', 'Models', 1),
            'ticket.item.contact'          => __('Alternate username'),
            'ticket.item.contactnumber'    => __('Alternate username number'),
            'ticket.item.user'             => User::getTypeName(1),
            'ticket.item.group'            => Group::getTypeName(1),
            'ticket.isdeleted'             => __('Deleted'),
            'ticket.numberofproblems'      => _x('quantity', 'Number of problems'),
            'ticket.numberofchanges'       => _x('quantity', 'Number of changes'),
            'ticket.numberofitems'         => _x('quantity', 'Number of items'),
            'ticket.numberoflinkedprojecttasks' => _x('quantity', 'Number of linked project tasks'),
            'ticket.autoclose'             => __('Automatic closing of solved tickets after'),
            'ticket.location'              => Location::getTypeName(1),
            'ticket.location.comment'      => __('Location comments'),
            'ticket.location.room'         => __('Room number'),
            'ticket.location.building'     => __('Building number'),
            'ticket.location.latitude'     => __('Latitude'),
            'ticket.location.longitude'    => __('Longitude'),
            'ticket.location.altitude'     => __('Altitude'),
            'ticket.location.address'      => __('Address'),
            'ticket.location.postcode'     => __('Postal code'),
            'ticket.location.town'         => __('Town'),
            'ticket.location.state'        => _x('location', 'State'),
            'ticket.location.country'      => __('Country'),
            'ticket.globalvalidation'      => __('Global approval status'),
            'ticket.solution.approval.description'  => __('Solution rejection comment'),
            'ticket.solution.approval.date'         => __('Solution rejection date'),
            'ticket.solution.approval.author'       => __('Approver'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag'    => $tag,
                'label'  => $label,
                'value'  => true,
                'events' => NotificationTarget::TAG_FOR_ALL_EVENTS,
            ]);
        }

        //Events specific for validation
        $tags = ['validation.author'            => _n('Requester', 'Requesters', 1),
            'validation.status'            => __('Status of the approval request'),
            'validation.submissiondate'    => sprintf(
                __('%1$s: %2$s'),
                __('Request'),
                _n('Date', 'Dates', 1)
            ),
            'validation.commentsubmission' => sprintf(
                __('%1$s: %2$s'),
                __('Request'),
                _n('Comment', 'Comments', Session::getPluralNumber())
            ),
            'validation.validationdate'    => sprintf(
                __('%1$s: %2$s'),
                CommonITILValidation::getTypeName(1),
                _n('Date', 'Dates', 1)
            ),
            'validation.validator_target_type'  => __('Approval target type (User or Group)'),
            'validation.validator_target'       => __('Approval target'),
            'validation.validator'              => __('Approver'),
            'validation.commentvalidation'      => sprintf(
                __('%1$s: %2$s'),
                CommonITILValidation::getTypeName(1),
                _n('Comment', 'Comments', Session::getPluralNumber())
            ),
        ];

        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag'    => $tag,
                'label'  => $label,
                'value'  => true,
                'events' => ['validation', 'validation_answer'],
            ]);
        }
        //Tags without lang for validation
        $tags = ['validation.submission.title'
                                          => __('An approval request has been submitted'),
            'validation.answer.title'
                                          => __('An answer to an approval request was produced'),
        ];

        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag'   => $tag,
                'label' => $label,
                'value' => true,
                'lang'  => false,
                'events' => ['validation', 'validation_answer'],
            ]);
        }

        //Foreach global tags
        $tags = [
            'validations'   => CommonITILValidation::getTypeName(Session::getPluralNumber()),
            'problems'      => Problem::getTypeName(Session::getPluralNumber()),
            'changes'       => Change::getTypeName(Session::getPluralNumber()),
            'items'         => _n('Associated item', 'Associated items', Session::getPluralNumber()),
            'documents'     => Document::getTypeName(Session::getPluralNumber()),
            'linkedprojecttasks' => _n('Linked project task', 'Linked project tasks', Session::getPluralNumber()),
        ];

        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag'     => $tag,
                'label'   => $label,
                'value'   => false,
                'foreach' => true,
            ]);
        }

        //Tags with just lang
        $tags = [
            'ticket.problems'         => Problem::getTypeName(Session::getPluralNumber()),
            'ticket.changes'          => Change::getTypeName(Session::getPluralNumber()),
            'ticket.autoclosewarning'
                     => sprintf(
                         _n(
                             'Without a reply, the ticket will be automatically closed after %s day',
                             'Without a reply, the ticket will be automatically closed after %s days',
                             2
                         ),
                         '?'
                     ),
            'ticket.linkedprojecttasks'  => _n('Linked project task', 'Linked project tasks', Session::getPluralNumber()),
        ];

        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag'   => $tag,
                'label' => $label,
                'value' => false,
                'lang'  => true,
            ]);
        }

        //Foreach tag for alertnotclosed
        $this->addTagToList(['tag'     => 'tickets',
            'label'   => __('Not solved tickets'),
            'value'   => false,
            'foreach' => true,
            'events'  => ['alertnotclosed'],
        ]);

        //Tags without lang
        $tags = ['ticket.urlvalidation'    => sprintf(
            __('%1$s: %2$s'),
            __('Approval request'),
            __('URL')
        ),
            'problem.id'              => sprintf(__('%1$s: %2$s'), Problem::getTypeName(1), __('ID')),
            'problem.date'            => sprintf(__('%1$s: %2$s'), Problem::getTypeName(1), _n('Date', 'Dates', 1)),
            'problem.url'             => sprintf(__('%1$s: %2$s'), Problem::getTypeName(1), ('URL')),
            'problem.title'           => sprintf(
                __('%1$s: %2$s'),
                Problem::getTypeName(1),
                __('Title')
            ),
            'problem.content'         => sprintf(
                __('%1$s: %2$s'),
                Problem::getTypeName(1),
                __('Description')
            ),
            'change.id'               => sprintf(__('%1$s: %2$s'), Change::getTypeName(1), __('ID')),
            'change.date'             => sprintf(__('%1$s: %2$s'), Change::getTypeName(1), _n('Date', 'Dates', 1)),
            'change.url'              => sprintf(__('%1$s: %2$s'), Change::getTypeName(1), ('URL')),
            'change.title'            => sprintf(
                __('%1$s: %2$s'),
                Change::getTypeName(1),
                __('Title')
            ),
            'change.content'          => sprintf(
                __('%1$s: %2$s'),
                Change::getTypeName(1),
                __('Description')
            ),
            'linkedprojecttask.id'        => sprintf(
                __('%1$s: %2$s'),
                _n('Linked project task', 'Linked project tasks', 1),
                __('ID')
            ),
            'linkedprojecttask.url'       => sprintf(
                __('%1$s: %2$s'),
                _n('Linked project task', 'Linked project tasks', 1),
                __('URL')
            ),
            'linkedprojecttask.name'     => sprintf(
                __('%1$s: %2$s'),
                _n('Linked project task', 'Linked project tasks', 1),
                __('Name')
            ),
            'linkedprojecttask.content'   => sprintf(
                __('%1$s: %2$s'),
                _n('Linked project task', 'Linked project tasks', 1),
                __('Description')
            ),
            'linkedprojecttask.planstartdate'   => sprintf(
                __('%1$s: %2$s'),
                _n('Linked project task', 'Linked project tasks', 1),
                __('Planned start date')
            ),
            'linkedprojecttask.planenddate'   => sprintf(
                __('%1$s: %2$s'),
                _n('Linked project task', 'Linked project tasks', 1),
                __('Planned end date')
            ),
            'linkedprojecttask.realstartdate'   => sprintf(
                __('%1$s: %2$s'),
                _n('Linked project task', 'Linked project tasks', 1),
                __('Real start date')
            ),
            'linkedprojecttask.realenddate'   => sprintf(
                __('%1$s: %2$s'),
                _n('Linked project task', 'Linked project tasks', 1),
                __('Real end date')
            ),
        ];

        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag'   => $tag,
                'label' => $label,
                'value' => true,
                'lang'  => false,
            ]);
        }

        //Tickets with a fixed set of values
        $allowed_validation = [];
        $status = TicketValidation::getAllStatusArray(false, true);
        foreach ($status as $key => $value) {
            $allowed_validation[] = $key;
        }

        $tags = ['validation.storestatus'
                     => ['text'           => __('Status value in database'),
                         'allowed_values' => $allowed_validation,
                     ],
        ];

        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag'            => $tag,
                'label'          => $label['text'],
                'value'          => true,
                'lang'           => false,
                'allowed_values' => $label['allowed_values'],
            ]);
        }

        asort($this->tag_descriptions);
    }
}
