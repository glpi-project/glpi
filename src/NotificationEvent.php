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
 * Class which manages notification events
 **/
class NotificationEvent extends CommonDBTM
{
    protected static bool $notable = true;

    #[Override]
    public static function getTypeName($nb = 0)
    {
        return _n('Event', 'Events', $nb);
    }


    /**
     * @param class-string<CommonGLPI> $itemtype Item type
     * @param array                    $options  array to pass to showFromArray or $value
     *
     * @return string
     */
    public static function dropdownEvents($itemtype, $options = [])
    {

        $p['name']                = 'event';
        $p['display']             = true;
        $p['value']               = '';
        $p['display_emptychoice'] = true;

        if (is_array($options) && count($options)) {
            foreach ($options as $key => $val) {
                $p[$key] = $val;
            }
        }

        $events = [];
        $target = NotificationTarget::getInstanceByType($itemtype);
        if ($target) {
            $events = $target->getAllEvents();
        }
        return Dropdown::showFromArray($p['name'], $events, $p);
    }


    /**
     * retrieve the label for an event
     *
     * @since 0.83
     *
     * @param class-string<CommonGLPI> $itemtype name of the type
     * @param string                   $event    name of the event
     *
     * @return string
     */
    public static function getEventName($itemtype, $event)
    {

        $events = [];
        $target = NotificationTarget::getInstanceByType($itemtype);
        if ($target) {
            $events = $target->getAllEvents();
            if (isset($events[$event])) {
                return $events[$event];
            }
        }
        return NOT_AVAILABLE;
    }


    /**
     * Get, among the items grouped in a single notification (see NotificationTarget::getGroupedItemsOptionName()),
     * the ones matching the filter of at least one active notification of the event.
     *
     * @param string                   $event
     * @param class-string<CommonDBTM> $itemtype
     * @param int                      $entity
     * @param int[]                    $ids
     *
     * @return int[]
     */
    public static function getGroupedItemsIdsToNotify(string $event, string $itemtype, int $entity, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $notified_ids = [];
        foreach (Notification::getNotificationsByEventAndType($event, $itemtype, $entity) as $data) {
            $notification = Notification::getById($data['id']);
            if (!$notification instanceof Notification) {
                continue;
            }
            $notified_ids = array_merge($notified_ids, $notification->getItemsIdsMatchingFilter($itemtype, $ids));
        }

        return array_values(array_intersect($ids, $notified_ids));
    }

    /**
     * Raise a notification event
     *
     * @param string          $event   the event raised for the itemtype
     * @param CommonGLPI      $item    the object which raised the event
     * @param array           $options array of options used
     *                                 Set require_delivery to return true only if a recipient accepted the notification.
     * @param CommonDBTM|null $trigger item that raises the notification (in case notification was raised by a child item)
     * @param string          $label   used for debugEvent()
     * @param int|null        $notifications_id only send this notification, instead of all the notifications of the event
     *
     * @return bool
     *
     * @since 11.0.0 Param `$trigger` has been added.
     * @since 13.0.0 Param `$notifications_id` has been added.
     **/
    public static function raiseEvent($event, $item, $options = [], ?CommonDBTM $trigger = null, $label = '', ?int $notifications_id = null)
    {
        global $CFG_GLPI;

        $processed = [];
        //If notifications are enabled in GLPI's configuration
        if ($CFG_GLPI["use_notifications"] && Notification_NotificationTemplate::hasActiveMode()) {
            $notificationtarget = NotificationTarget::getInstance($item, $event, $options);
            if (!$notificationtarget) {
                return false;
            }

            //Process more infos (for example for tickets)
            $notificationtarget->addAdditionnalInfosForTarget();

            //Foreach notification
            $notifications = Notification::getNotificationsByEventAndType(
                $event,
                $item::class,
                $notificationtarget->getEntity()
            );

            $grouped_items_option = $notificationtarget->getGroupedItemsOptionName();
            foreach ($notifications as $data) {
                if ($notifications_id !== null && (int) $data['id'] !== $notifications_id) {
                    continue;
                }
                $notification_options = $options;

                // Check notification filter
                $notification = Notification::getById($data['id']);
                if (!$notification instanceof Notification) {
                    continue;
                }
                if (
                    $item instanceof CommonDBTM
                    && $item->isNewItem()
                    && $grouped_items_option !== null
                    && isset($options[$grouped_items_option])
                ) {
                    // Several items are grouped in a single notification: the filter applies to each of them
                    $matching_ids = $notification->getItemsIdsMatchingFilter(
                        $item::class,
                        array_map('intval', array_keys($options[$grouped_items_option]))
                    );
                    if ($matching_ids === []) {
                        continue;
                    }
                    $notification_options[$grouped_items_option] = array_intersect_key(
                        $options[$grouped_items_option],
                        array_flip($matching_ids)
                    );
                } elseif ($item instanceof CommonDBTM && !$notification->itemMatchFilter($item)) {
                    continue;
                }

                $notificationtarget->clearAddressesList();
                $notificationtarget->setMode($data['mode']);
                $notificationtarget->setAllowResponse((bool) $data['allow_response']);

                // Get template's information
                $template = new NotificationTemplate();
                $template->getFromDB($data['notificationtemplates_id']);
                $template->resetComputedTemplates();

                $notify_me = false;
                $emitter = null;

                if (
                    Session::isCron() // Ticket has been created by a crontask
                    || isCommandLine() // Ticket has been created by a CLI command
                    || isset($_SESSION['mailcollector_user']) // Ticket has been created by the mail collector (even manually)
                ) {
                    // Cron notify me
                    $notify_me = true;

                    // If mailcollector_user is set, use the given user preferences
                    if (isset($_SESSION['mailcollector_user'])) {
                        $mailcollector_user = $_SESSION['mailcollector_user'];

                        if (is_int($mailcollector_user)) {
                            // Try to load the given user and his preferences
                            $user = new User();
                            $res = $user->getFromDB($_SESSION['mailcollector_user']);

                            if ($res) {
                                $user->computePreferences();
                                $notify_me = $user->fields['notification_to_myself'];
                                $emitter = $_SESSION['mailcollector_user'];
                            }
                        } else {
                            // Special case for anonymous helpdesk, we have an email
                            // instead of an ID
                            // -> load the global conf and use the email as the emitter
                            $notify_me = $CFG_GLPI['notification_to_myself'];
                            $emitter = $mailcollector_user;
                        }
                    }
                } else {
                    // Not cron see my pref
                    $notify_me = $_SESSION['glpinotification_to_myself'];
                }

                $notification_options['mode'] = $data['mode'];
                if (!isset($processed[$data['mode']])) { // targets list per mode to avoid spam
                    $processed[$data['mode']] = [];
                }
                $notification_options['processed'] = &$processed[$data['mode']];
                $eventclass = Notification_NotificationTemplate::getModeClass($data['mode'], 'event');
                if (class_exists($eventclass)) {
                    $eventclass::raise(
                        $event,
                        $item,
                        $notification_options,
                        $label,
                        $data,
                        $notificationtarget->setEvent($eventclass),
                        $template,
                        $notify_me,
                        $emitter,
                        $trigger
                    );
                } else {
                    trigger_error(
                        'Missing event class for mode ' . $data['mode'] . ' (' . $eventclass . ')',
                        E_USER_WARNING
                    );
                    $mode = Notification_NotificationTemplate::getMode($data['mode']);
                    if (is_array($mode) && !empty($mode['label'])) {
                        $label = $mode['label'];
                    } else {
                        $label = sprintf('%s (%s)', NOT_AVAILABLE, $data['mode']);
                    }
                    Session::addMessageAfterRedirect(
                        htmlescape(sprintf(__('Unable to send notification using %1$s'), $label)),
                        true,
                        ERROR
                    );
                }
            }
        }
        return empty($options['require_delivery']) || self::hasNotifiedRecipients($processed);
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $recipients_by_mode
     *        Each mode populates its list through the reference passed to its raise method.
     */
    private static function hasNotifiedRecipients(array $recipients_by_mode): bool
    {
        return array_filter($recipients_by_mode) !== [];
    }
}
