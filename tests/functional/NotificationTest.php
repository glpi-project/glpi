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

namespace tests\units;

use Change;
use Computer;
use Config;
use Contract;
use Document;
use Document_Item;
use Entity;
use GdImage;
use Glpi\DBAL\QueryExpression;
use Glpi\Search\CriteriaFilter;
use Glpi\Tests\DbTestCase;
use GLPIMailer;
use Group;
use Group_User;
use ITILFollowup;
use ITILSolution;
use Log;
use NetworkPort;
use NetworkPortEthernet;
use Notification;
use Notification_NotificationTemplate;
use NotificationEvent;
use NotificationEventMailing;
use NotificationSetting;
use NotificationTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Problem;
use Psr\Log\LogLevel;
use QueuedNotification;
use ReflectionClass;
use Session;
use Symfony\Component\Mailer\DelayedEnvelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Ticket;
use TicketTask;
use User;

use function Safe\json_encode;

/* Test for inc/notification.class.php */

class NotificationTest extends DbTestCase
{
    public function testAttachDocumentsChangeIsLogged(): void
    {
        $this->login();

        $notification = $this->createItem(Notification::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
            'itemtype'    => Ticket::class,
            'event'       => 'new',
        ]);
        $this->updateItem(Notification::class, $notification->getID(), [
            'attach_documents' => NotificationSetting::ATTACH_ALL_DOCUMENTS,
        ]);

        $history = array_values(array_filter(
            Log::getHistoryData($notification),
            static fn(array $entry): bool => $entry['field'] === __('Add documents')
        ));
        $this->assertCount(1, $history);
        $this->assertStringContainsString(__('Use global config'), $history[0]['change']);
        $this->assertStringContainsString(__('All documents'), $history[0]['change']);
    }

    public function testGetMailingSignature()
    {
        global $CFG_GLPI;

        $this->login();

        $root    = getItemByTypeName('Entity', 'Root entity', true);
        $parent  = getItemByTypeName('Entity', '_test_root_entity', true);
        $child_1 = getItemByTypeName('Entity', '_test_child_1', true);
        $child_2 = getItemByTypeName('Entity', '_test_child_2', true);

        $CFG_GLPI['mailing_signature'] = 'global_signature';

        $this->assertEquals("global_signature", Notification::getMailingSignature($parent));
        $this->assertEquals("global_signature", Notification::getMailingSignature($child_1));
        $this->assertEquals("global_signature", Notification::getMailingSignature($child_2));

        $entity = new Entity();
        $this->assertTrue($entity->update([
            'id'                => $root,
            'mailing_signature' => "signature_root",
        ]));

        $this->assertEquals("signature_root", Notification::getMailingSignature($parent));
        $this->assertEquals("signature_root", Notification::getMailingSignature($child_1));
        $this->assertEquals("signature_root", Notification::getMailingSignature($child_2));

        $this->assertTrue($entity->update([
            'id'                => $parent,
            'mailing_signature' => "signature_parent",
        ]));

        $this->assertEquals("signature_parent", Notification::getMailingSignature($parent));
        $this->assertEquals("signature_parent", Notification::getMailingSignature($child_1));
        $this->assertEquals("signature_parent", Notification::getMailingSignature($child_2));

        $this->assertTrue($entity->update([
            'id'                => $child_1,
            'mailing_signature' => "signature_child_1",
        ]));

        $this->assertEquals("signature_parent", Notification::getMailingSignature($parent));
        $this->assertEquals("signature_child_1", Notification::getMailingSignature($child_1));
        $this->assertEquals("signature_parent", Notification::getMailingSignature($child_2));

        $this->assertTrue($entity->update([
            'id'                => $child_2,
            'mailing_signature' => "signature_child_2",
        ]));

        $this->assertEquals("signature_parent", Notification::getMailingSignature($parent));
        $this->assertEquals("signature_child_1", Notification::getMailingSignature($child_1));
        $this->assertEquals("signature_child_2", Notification::getMailingSignature($child_2));
    }

    /**
     * Functionnal test on filtering a notification's target
     *
     * @return void
     */
    public function testFilter(): void
    {
        global $CFG_GLPI, $DB;

        $target_notification = "New Ticket";
        $entity = getItemByTypeName("Entity", "_test_root_entity", true);

        $this->login();
        $this->assertEquals(0, countElementsInTable(QueuedNotification::getTable()));

        // Enable notifications
        $CFG_GLPI['use_notifications'] = true;
        $CFG_GLPI['notifications_mailing'] = true;

        // Activate only new followup notification
        $success = $DB->update(Notification::getTable(), ['is_active' => false], [
            'name' => ['<>', $target_notification],
        ]);
        $this->assertTrue($success);
        $this->assertEquals(
            1,
            countElementsInTable(
                Notification::getTable(),
                ['is_active' => true]
            )
        );

        // Create categories
        $cat_A = $this->createItem("ITILCategory", ["name" => "cat A"]);
        $cat_B = $this->createItem("ITILCategory", ["name" => "cat B"]);

        // Filter notification on category
        /** @var Notification $notification */
        $notification = getItemByTypeName("Notification", $target_notification);
        $success = $notification->saveFilter([
            [
                "link"       => "and",
                "field"      => 7,                      // Category
                "searchtype" => "equals",
                "value"      => $cat_B->fields['id'],
            ],
        ]);
        $this->assertTrue($success);

        // Create tickets
        $this->createItem("Ticket", [
            "name"              => "Test",
            "content"           => "Test",
            "itilcategories_id" => $cat_A->fields['id'],
            "entities_id"       => $entity,
        ]);
        $this->assertEquals(0, countElementsInTable(QueuedNotification::getTable()));

        $this->createItem("Ticket", [
            "name"              => "Test",
            "content"           => "Test",
            "itilcategories_id" => $cat_B->fields['id'],
            "entities_id"       => $entity,
        ]);
        $this->assertEquals(1, countElementsInTable(QueuedNotification::getTable()));
    }

    protected function attachedDocumentsProvider(): iterable
    {
        $entity = getItemByTypeName('Entity', '_test_root_entity', true);

        $update_ticket_notif   = new Notification();
        $this->assertTrue($update_ticket_notif->getFromDBByCrit(['itemtype' => Ticket::class, 'event' => 'update']));
        $update_followup_notif = new Notification();
        $this->assertTrue($update_followup_notif->getFromDBByCrit(['itemtype' => Ticket::class, 'event' => 'update_followup']));
        $update_task_notif = new Notification();
        $this->assertTrue($update_task_notif->getFromDBByCrit(['itemtype' => Ticket::class, 'event' => 'update_task']));

        // Create a ticket and attach documents to it
        $filename = $this->createUploadedImage($prefix = uniqid('', true));
        $ticket = new Ticket();
        $ticket_id = $ticket->add([
            'name'        => __FUNCTION__,
            'content'     => <<<HTML
<p>Test ticket with image</p>
<p><img id="aaaaaaaa-aaaaaaaa-aaaaaaaaaaaaaa.00000000" src="data:image/png;base64,aaa=" /></p>
HTML,
            'entities_id' => $entity,
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                'aaaaaaaa-aaaaaaaa-aaaaaaaaaaaaaa.00000000',
            ],
            '_prefix_filename' => [
                $prefix,
            ],
            '_users_id_requester' => Session::getLoginUserID(),
            '_users_id_requester_notif'  => [
                'use_notification'  => 1,
                'alternative_email' => '',
            ],
        ]);
        $this->assertGreaterThan(0, $ticket_id);
        $ticket_img = new Document();
        $this->assertTrue($ticket_img->getFromDBByCrit(['tag' => 'aaaaaaaa-aaaaaaaa-aaaaaaaaaaaaaa.00000000']));

        $ticket_doc = $this->createTxtDocument();
        $this->createItem(
            Document_Item::class,
            [
                'documents_id' => $ticket_doc->getID(),
                'itemtype'     => $ticket->getType(),
                'items_id'     => $ticket->getID(),
            ]
        );

        // Create a followup and attach documents to it
        $filename = $this->createUploadedImage($prefix = uniqid('', true));
        $followup = new ITILFollowup();
        $followup_id = $followup->add([
            'itemtype'     => $ticket->getType(),
            'items_id'     => $ticket->getID(),
            'content'     => <<<HTML
<p>Test followup with image</p>
<p><img id="bbbbbbbb-bbbbbbbb-bbbbbbbbbbbbbb.00000000" src="data:image/png;base64,bbb=" /></p>
HTML,
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                'bbbbbbbb-bbbbbbbb-bbbbbbbbbbbbbb.00000000',
            ],
            '_prefix_filename' => [
                $prefix,
            ],
        ]);
        $this->assertGreaterThan(0, $followup_id);
        $followup_img = new Document();
        $this->assertTrue($followup_img->getFromDBByCrit(['tag' => 'bbbbbbbb-bbbbbbbb-bbbbbbbbbbbbbb.00000000']));

        $followup_doc = $this->createTxtDocument();
        $this->createItem(
            Document_Item::class,
            [
                'documents_id' => $followup_doc->getID(),
                'itemtype'     => $followup->getType(),
                'items_id'     => $followup->getID(),
            ]
        );

        // Create a task and attach documents to it
        $filename = $this->createUploadedImage($prefix = uniqid('', true));
        $task = new TicketTask();
        $task_id = $task->add([
            'tickets_id'  => $ticket->getID(),
            'content'     => <<<HTML
<p>Test task with image</p>
<p><img id="cccccccc-cccccccc-cccccccccccccc.00000000" src="data:image/png;base64,ccc=" /></p>
HTML,
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                'cccccccc-cccccccc-cccccccccccccc.00000000',
            ],
            '_prefix_filename' => [
                $prefix,
            ],
        ]);
        $this->assertGreaterThan(0, $task_id);
        $task_img = new Document();
        $this->assertTrue($task_img->getFromDBByCrit(['tag' => 'cccccccc-cccccccc-cccccccccccccc.00000000']));

        $task_doc = $this->createTxtDocument();
        $this->createItem(
            Document_Item::class,
            [
                'documents_id' => $task_doc->getID(),
                'itemtype'     => $task->getType(),
                'items_id'     => $task->getID(),
            ]
        );

        foreach ([true, false] as $send_html) {
            $ticket_attachments   = [$ticket_doc];
            $followup_attachments = [$followup_doc];
            $task_attachments     = [$task_doc];
            if ($send_html === false) {
                $ticket_attachments[]   = $ticket_img;
                $followup_attachments[] = $followup_img;
                $task_attachments[]     = $task_img;
            }

            // No documents, inherited from global config
            yield [
                'global_config'        => NotificationSetting::ATTACH_NO_DOCUMENT,
                'notif_config'         => NotificationSetting::ATTACH_INHERIT,
                'notification'         => $update_ticket_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $ticket,
                'expected_attachments' => [],
            ];
            yield [
                'global_config'        => NotificationSetting::ATTACH_NO_DOCUMENT,
                'notif_config'         => NotificationSetting::ATTACH_INHERIT,
                'notification'         => $update_followup_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $followup,
                'expected_attachments' => [],
            ];
            yield [
                'global_config'        => NotificationSetting::ATTACH_NO_DOCUMENT,
                'notif_config'         => NotificationSetting::ATTACH_INHERIT,
                'notification'         => $update_task_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $task,
                'expected_attachments' => [],
            ];

            // All documents, inherited from global config
            yield [
                'global_config'        => NotificationSetting::ATTACH_ALL_DOCUMENTS,
                'notif_config'         => NotificationSetting::ATTACH_INHERIT,
                'notification'         => $update_ticket_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $ticket,
                'expected_attachments' => array_merge($ticket_attachments, $followup_attachments, $task_attachments),
            ];
            yield [
                'global_config'        => NotificationSetting::ATTACH_ALL_DOCUMENTS,
                'notif_config'         => NotificationSetting::ATTACH_INHERIT,
                'notification'         => $update_followup_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $followup,
                'expected_attachments' => array_merge($ticket_attachments, $followup_attachments, $task_attachments),
            ];
            yield [
                'global_config'      => NotificationSetting::ATTACH_ALL_DOCUMENTS,
                'notif_config'       => NotificationSetting::ATTACH_INHERIT,
                'notification'       => $update_task_notif,
                'send_html'          => $send_html,
                'item_to_update'     => $task,
                'expected_attachments' => array_merge($ticket_attachments, $followup_attachments, $task_attachments),
            ];

            // Trigger documents only, inherited from global config
            yield [
                'global_config'        => NotificationSetting::ATTACH_FROM_TRIGGER_ONLY,
                'notif_config'         => NotificationSetting::ATTACH_INHERIT,
                'notification'         => $update_ticket_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $ticket,
                'expected_attachments' => $ticket_attachments,
            ];
            yield [
                'global_config'        => NotificationSetting::ATTACH_FROM_TRIGGER_ONLY,
                'notif_config'         => NotificationSetting::ATTACH_INHERIT,
                'notification'         => $update_followup_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $followup,
                'expected_attachments' => $followup_attachments,
            ];
            yield [
                'global_config'       => NotificationSetting::ATTACH_FROM_TRIGGER_ONLY,
                'notif_config'        => NotificationSetting::ATTACH_INHERIT,
                'notification'        => $update_task_notif,
                'send_html'           => $send_html,
                'item_to_update'      => $task,
                'expected_attachments' => $task_attachments,
            ];

            // No documents, defined by notification config
            yield [
                'global_config'        => NotificationSetting::ATTACH_ALL_DOCUMENTS, // will be overriden
                'notif_config'         => NotificationSetting::ATTACH_NO_DOCUMENT,
                'notification'         => $update_ticket_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $ticket,
                'expected_attachments' => [],
            ];
            yield [
                'global_config'       => NotificationSetting::ATTACH_ALL_DOCUMENTS, // will be overriden
                'notif_config'        => NotificationSetting::ATTACH_NO_DOCUMENT,
                'notification'        => $update_followup_notif,
                'send_html'           => $send_html,
                'item_to_update'      => $followup,
                'expected_attachments' => [],
            ];
            yield [
                'global_config'        => NotificationSetting::ATTACH_ALL_DOCUMENTS, // will be overriden
                'notif_config'         => NotificationSetting::ATTACH_NO_DOCUMENT,
                'notification'         => $update_task_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $task,
                'expected_attachments' => [],
            ];

            // All documents, defined by notification configig
            yield [
                'global_config'        => NotificationSetting::ATTACH_NO_DOCUMENT, // will be overriden
                'notif_config'         => NotificationSetting::ATTACH_ALL_DOCUMENTS,
                'notification'         => $update_ticket_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $ticket,
                'expected_attachments' => array_merge($ticket_attachments, $followup_attachments, $task_attachments),
            ];
            yield [
                'global_config'        => NotificationSetting::ATTACH_NO_DOCUMENT, // will be overriden
                'notif_config'         => NotificationSetting::ATTACH_ALL_DOCUMENTS,
                'notification'         => $update_followup_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $followup,
                'expected_attachments' => array_merge($ticket_attachments, $followup_attachments, $task_attachments),
            ];
            yield [
                'global_config'        => NotificationSetting::ATTACH_NO_DOCUMENT, // will be overriden
                'notif_config'         => NotificationSetting::ATTACH_ALL_DOCUMENTS,
                'notification'         => $update_task_notif,
                'send_html'            => $send_html,
                'item_to_update'       => $task,
                'expected_attachments' => array_merge($ticket_attachments, $followup_attachments, $task_attachments),
            ];
        }
    }

    /**
     * Create a mock mail transport that captures sent emails.
     */
    private function createCapturingTransport(): AbstractTransport
    {
        return new class extends AbstractTransport {
            public $sent_email;

            protected function doSend(SentMessage $message): void
            {
                $envelope_reflection = new ReflectionClass(DelayedEnvelope::class);
                $this->sent_email = $envelope_reflection->getProperty('message')->getValue($message->getEnvelope());
            }

            public function __toString(): string
            {
                return 'test://';
            }
        };
    }

    /**
     * Send queued notifications and return the email attachments.
     *
     * @return DataPart[]
     */
    private function sendAndGetAttachments(array $queued_notifications): array
    {
        $transport = $this->createCapturingTransport();

        NotificationEventMailing::setMailer(new GLPIMailer($transport));
        NotificationEventMailing::send($queued_notifications);
        NotificationEventMailing::setMailer(null);

        return $transport->sent_email->getAttachments();
    }

    /**
     * Activate only the notification matching the given itemtype and event,
     * deactivating all others and resetting attach_documents to INHERIT.
     */
    private function activateOnlyNotification(string $itemtype, string $event): void
    {
        global $DB;

        $notification = new Notification();
        $this->assertTrue($notification->getFromDBByCrit(['itemtype' => $itemtype, 'event' => $event]));

        $this->assertTrue($DB->update(
            Notification::getTable(),
            ['is_active' => false],
            ['id' => ['<>', $notification->getID()]]
        ));
        $this->updateItem(Notification::class, $notification->getID(), [
            'is_active'        => 1,
            'attach_documents' => NotificationSetting::ATTACH_INHERIT,
        ]);
    }

    public function testAttachedDocuments(): void
    {
        global $CFG_GLPI, $DB;

        $this->login();

        $transport = $this->createCapturingTransport();

        $provider = $this->attachedDocumentsProvider();
        foreach ($provider as $row) {
            $global_config = $row['global_config'];
            $notif_config = $row['notif_config'];
            $notification = $row['notification'];
            $send_html = $row['send_html'];
            $item_to_update = $row['item_to_update'];
            $expected_attachments = $row['expected_attachments'];

            $notif_crit = [
                'is_deleted' => 0,
                'recipient'  => '_test_user@glpi.com',
            ];

            // Enable notifications
            $CFG_GLPI['use_notifications'] = $CFG_GLPI['notifications_mailing'] = true;

            // Ensure only tested notification is active
            $deactivated = $DB->update(
                Notification::getTable(),
                ['is_active' => false],
                ['id' => ['<>', $notification->getID()]]
            );
            $this->assertTrue($deactivated);
            $this->assertTrue($notification->update(['id' => $notification->getID(), 'is_active' => 1]));

            // Update global/notification configuration
            $CFG_GLPI['attach_ticket_documents_to_mail'] = $global_config;
            $this->assertTrue($notification->update(['id' => $notification->getID(), 'attach_documents' => $notif_config]));

            // Adapt notification template to send expected content format (HTML or plain text)
            $notification_notificationtemplate_it = $DB->request([
                'FROM' => 'glpi_notifications_notificationtemplates',
                'WHERE' => ['notifications_id' => $notification->getID()],
            ]);
            foreach ($notification_notificationtemplate_it as $notification_notificationtemplate_data) {
                $notificationtemplate_it = $DB->request([
                    'FROM' => 'glpi_notificationtemplates',
                    'WHERE' => ['id' => $notification_notificationtemplate_data['notificationtemplates_id']],
                ]);
                foreach ($notificationtemplate_it as $notificationtemplate_data) {
                    $template_updated = $DB->update(
                        'glpi_notificationtemplatetranslations',
                        ['content_html' => $send_html ? '<p>HTML</p>' : null],
                        ['notificationtemplates_id' => $notificationtemplate_data['id']]
                    );
                    $this->assertTrue($template_updated);
                }
            }

            // Ensure that there is no notification queued
            $this->assertEmpty(0, countElementsInTable(QueuedNotification::getTable(), $notif_crit));

            // Update item
            $updated = $item_to_update->update([
                'id' => $item_to_update->getID(),
                'content' => $item_to_update->fields['content'] . '<p>updated</p>',
            ]);
            $this->assertTrue($updated);

            // Check documents attached to notification
            $queued_notifications = getAllDataFromTable(QueuedNotification::getTable(), $notif_crit);
            $this->assertCount(1, $queued_notifications);

            NotificationEventMailing::setMailer(new GLPIMailer($transport));
            NotificationEventMailing::send($queued_notifications);
            NotificationEventMailing::setMailer(null);

            $attachments = $transport->sent_email->getAttachments();
            $this->assertCount(count($expected_attachments), $attachments);

            $attachement_filenames = [];
            foreach ($attachments as $attachment) {
                $this->assertInstanceOf(DataPart::class, $attachment);
                $attachement_filenames[] = $attachment->getFilename();
            }
            sort($attachement_filenames);

            $expected_filenames = [];
            foreach ($expected_attachments as $document) {
                $expected_filenames[] = $document->fields['filename'];
            }
            sort($expected_filenames);

            $this->assertEquals($expected_filenames, $attachement_filenames);
        }
    }

    public static function attachDocumentsToAnonymousProvider(): iterable
    {
        yield 'config missing' => [null, false];
        yield 'config disabled' => [0, false];
        yield 'config enabled' => [1, true];
    }

    #[DataProvider('attachDocumentsToAnonymousProvider')]
    public function testDocumentsAttachedToAnonymousRecipient(?int $config_value, bool $expected_attached): void
    {
        global $CFG_GLPI;

        $this->login();

        if ($config_value === null) {
            unset($CFG_GLPI['attach_documents_to_notifications_for_anonymous']);
        } else {
            $CFG_GLPI['attach_documents_to_notifications_for_anonymous'] = $config_value;
        }

        $ticket = $this->createItem(Ticket::class, [
            'name'    => __FUNCTION__,
            'content' => __FUNCTION__,
        ]);
        $document = $this->createImageDocument();
        $this->createItem(Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => Ticket::class,
            'items_id'     => $ticket->getID(),
        ]);

        // `recipient@glpi.com` does not belong to any user: it is an anonymous recipient.
        $queued = $this->createItem(QueuedNotification::class, [
            'itemtype'         => Ticket::class,
            'items_id'         => $ticket->getID(),
            'entities_id'      => $ticket->fields['entities_id'],
            'event'            => 'update',
            'mode'             => 'mailing',
            'name'             => __FUNCTION__,
            'sender'           => 'sender@glpi.com',
            'sendername'       => 'Sender',
            'recipient'        => 'recipient@glpi.com',
            'recipientname'    => 'Recipient',
            'body_text'        => 'text',
            'attach_documents' => NotificationSetting::ATTACH_ALL_DOCUMENTS,
        ]);

        $filenames = array_map(
            static fn(DataPart $attachment) => $attachment->getFilename(),
            $this->sendAndGetAttachments([$queued->fields])
        );

        $this->assertSame($expected_attached ? [$document->fields['filename']] : [], $filenames);
    }

    public function testSolutionDocumentsAttachedToSolvedNotification(): void
    {
        global $DB, $CFG_GLPI;

        $this->login();

        $entity = getItemByTypeName('Entity', '_test_root_entity', true);

        foreach ([Ticket::class, Change::class, Problem::class] as $itemtype) {
            // Arrange - Configure notifications
            $CFG_GLPI['use_notifications'] = true;
            $CFG_GLPI['notifications_mailing'] = true;
            $CFG_GLPI['attach_ticket_documents_to_mail'] = NotificationSetting::ATTACH_FROM_TRIGGER_ONLY;

            $this->activateOnlyNotification($itemtype, 'solved');
            $this->assertTrue($DB->delete(QueuedNotification::getTable(), [new QueryExpression('true')]));

            $notification_crit = [
                'is_deleted' => 0,
                'event'      => 'solved',
                'recipient'  => '_test_user@glpi.com',
            ];

            // Arrange - Create ITIL item with a solution and attach a document to it
            $itil_item = $this->createItem($itemtype, [
                'name'        => __FUNCTION__,
                'content'     => '<p>Test ' . $itemtype . '</p>',
                'entities_id' => $entity,
                '_users_id_requester' => Session::getLoginUserID(),
                '_users_id_requester_notif'  => [
                    'use_notification'  => 1,
                    'alternative_email' => '',
                ],
            ]);

            $solution_doc = $this->createTxtDocument();

            $this->assertEquals(0, countElementsInTable(QueuedNotification::getTable(), $notification_crit));

            $solution = $this->createItem(ITILSolution::class, [
                'itemtype' => $itemtype,
                'items_id' => $itil_item->getID(),
                'content'  => '<p>Solution with attachment</p>',
            ]);

            $this->createItem(Document_Item::class, [
                'documents_id' => $solution_doc->getID(),
                'itemtype'     => $solution->getType(),
                'items_id'     => $solution->getID(),
            ]);

            // Act - Retrieve queued notification
            $queued_notifications = getAllDataFromTable(QueuedNotification::getTable(), $notification_crit);

            // Assert - Solution is the trigger for the notification
            $this->assertCount(1, $queued_notifications);

            $queued = reset($queued_notifications);
            $this->assertEquals(ITILSolution::class, $queued['itemtype_trigger']);
            $this->assertEquals($solution->getID(), $queued['items_id_trigger']);

            // Act - Send queued notification and assert document is attached
            $attachments = $this->sendAndGetAttachments($queued_notifications);
            $this->assertCount(1, $attachments);
            $this->assertInstanceOf(DataPart::class, $attachments[0]);
            $this->assertEquals($solution_doc->fields['filename'], $attachments[0]->getFilename());
        }
    }

    public function testFollowupDocumentsAttachedToClosedNotification(): void
    {
        global $CFG_GLPI;

        $this->login();

        $entity = getItemByTypeName('Entity', '_test_root_entity', true);

        // Arrange - Configure notifications
        $CFG_GLPI['use_notifications'] = true;
        $CFG_GLPI['notifications_mailing'] = true;
        $CFG_GLPI['attach_ticket_documents_to_mail'] = NotificationSetting::ATTACH_FROM_TRIGGER_ONLY;

        $this->activateOnlyNotification(Ticket::class, 'closed');

        $notification_crit = [
            'is_deleted' => 0,
            'event'      => 'closed',
            'recipient'  => '_test_user@glpi.com',
        ];

        // Arrange - Create ticket with a solution, then a followup accepting it, and attach a document to the followup
        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => '<p>Test ticket</p>',
            'entities_id' => $entity,
            '_users_id_requester' => Session::getLoginUserID(),
            '_users_id_requester_notif'  => [
                'use_notification'  => 1,
                'alternative_email' => '',
            ],
        ]);

        $this->createItem(ITILSolution::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => '<p>Solution</p>',
        ]);

        $followup_doc = $this->createTxtDocument();

        $this->assertEquals(0, countElementsInTable(QueuedNotification::getTable(), $notification_crit));

        $followup = new ITILFollowup();
        $followup_id = $followup->add([
            'itemtype'  => Ticket::class,
            'items_id'  => $ticket->getID(),
            'content'   => 'Approving solution',
            'add_close' => 1,
        ]);
        $this->assertGreaterThan(0, $followup_id);
        $followup->getFromDB($followup_id);

        $this->createItem(Document_Item::class, [
            'documents_id' => $followup_doc->getID(),
            'itemtype'     => $followup->getType(),
            'items_id'     => $followup->getID(),
        ]);

        // Act - Retrieve queued notification
        $queued_notifications = getAllDataFromTable(QueuedNotification::getTable(), $notification_crit);

        // Assert - Followup is the trigger for the notification
        $this->assertCount(1, $queued_notifications);

        $queued = reset($queued_notifications);
        $this->assertEquals(ITILFollowup::class, $queued['itemtype_trigger']);
        $this->assertEquals($followup->getID(), $queued['items_id_trigger']);

        // Act - Send queued notification and assert followup document is attached
        $attachments = $this->sendAndGetAttachments($queued_notifications);
        $this->assertCount(1, $attachments);
        $this->assertInstanceOf(DataPart::class, $attachments[0]);
        $this->assertEquals($followup_doc->fields['filename'], $attachments[0]->getFilename());
    }

    public function testFollowupDocumentsAttachedToRejectSolutionNotification(): void
    {
        global $CFG_GLPI, $DB;

        $this->login();

        $entity = getItemByTypeName('Entity', '_test_root_entity', true);

        // Arrange - Configure notifications
        $CFG_GLPI['use_notifications'] = true;
        $CFG_GLPI['notifications_mailing'] = true;
        $CFG_GLPI['attach_ticket_documents_to_mail'] = NotificationSetting::ATTACH_FROM_TRIGGER_ONLY;

        $this->assertTrue($DB->update(
            Notification::getTable(),
            ['is_active' => false],
            [new QueryExpression('true')]
        ));

        $closed_notif = new Notification();
        $this->assertTrue($closed_notif->getFromDBByCrit(['itemtype' => Ticket::class, 'event' => 'closed']));
        $closed_template_link = $DB->request([
            'FROM'  => 'glpi_notifications_notificationtemplates',
            'WHERE' => ['notifications_id' => $closed_notif->getID()],
        ])->current();

        $rejectsolution_notif = $this->createItem(Notification::class, [
            'name'             => 'Solution rejected test',
            'itemtype'         => Ticket::class,
            'event'            => 'rejectsolution',
            'is_active'        => 1,
            'is_recursive'     => 1,
            'entities_id'      => 0,
            'attach_documents' => NotificationSetting::ATTACH_INHERIT,
        ]);
        $this->createItem(Notification_NotificationTemplate::class, [
            'notifications_id'         => $rejectsolution_notif->getID(),
            'mode'                     => 'mailing',
            'notificationtemplates_id' => $closed_template_link['notificationtemplates_id'],
        ]);
        $this->createItem(NotificationTarget::class, [
            'notifications_id' => $rejectsolution_notif->getID(),
            'type'             => Notification::USER_TYPE,
            'items_id'         => Notification::AUTHOR,
        ]);

        $notification_crit = [
            'is_deleted' => 0,
            'event'      => 'rejectsolution',
            'recipient'  => '_test_user@glpi.com',
        ];

        // Arrange - Create ticket with a solution, then a followup rejecting it, and attach a document to the followup
        $this->updateItem(Entity::class, $entity, ['autoclose_delay' => Entity::CONFIG_NEVER]);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => '<p>Test ticket</p>',
            'entities_id' => $entity,
            '_users_id_requester' => Session::getLoginUserID(),
            '_users_id_requester_notif'  => [
                'use_notification'  => 1,
                'alternative_email' => '',
            ],
        ]);

        $this->createItem(ITILSolution::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => '<p>Solution</p>',
        ]);

        $followup_doc = $this->createTxtDocument();

        $this->assertEquals(0, countElementsInTable(QueuedNotification::getTable(), $notification_crit));

        $followup = new ITILFollowup();
        $followup_id = $followup->add([
            'itemtype'   => Ticket::class,
            'items_id'   => $ticket->getID(),
            'content'    => 'Rejecting solution',
            'add_reopen' => 1,
        ]);
        $this->assertGreaterThan(0, $followup_id);
        $followup->getFromDB($followup_id);

        $this->createItem(Document_Item::class, [
            'documents_id' => $followup_doc->getID(),
            'itemtype'     => $followup->getType(),
            'items_id'     => $followup->getID(),
        ]);

        // Act - Retrieve queued notification
        $queued_notifications = getAllDataFromTable(QueuedNotification::getTable(), $notification_crit);

        // Assert - Followup is the trigger for the notification
        $this->assertCount(1, $queued_notifications);

        $queued = reset($queued_notifications);
        $this->assertEquals(ITILFollowup::class, $queued['itemtype_trigger']);
        $this->assertEquals($followup->getID(), $queued['items_id_trigger']);

        // Act - Send queued notification and assert followup document is attached
        $attachments = $this->sendAndGetAttachments($queued_notifications);
        $this->assertCount(1, $attachments);
        $this->assertInstanceOf(DataPart::class, $attachments[0]);
        $this->assertEquals($followup_doc->fields['filename'], $attachments[0]->getFilename());
    }

    /**
     * Create an image document, optionally forcing its filename.
     */
    private function createImageDocument(?string $forced_filename = null): Document
    {
        global $DB;

        $uploaded = $this->createUploadedImage('inline');
        $document = $this->createItem(Document::class, [
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            '_filename'   => [$uploaded],
        ]);
        if ($forced_filename !== null) {
            $this->assertTrue($DB->update(Document::getTable(), ['filename' => $forced_filename], ['id' => $document->getID()]));
            $this->assertTrue($document->getFromDB($document->getID()));
        }

        return $document;
    }

    /**
     * Queue an HTML mail notification on the given computer and send it.
     */
    private function sendHtmlNotification(Computer $computer, string $body_html): Email
    {
        global $CFG_GLPI;

        $CFG_GLPI['use_notifications'] = $CFG_GLPI['notifications_mailing'] = true;

        $queued = $this->createItem(QueuedNotification::class, [
            'itemtype'         => Computer::class,
            'items_id'         => $computer->getID(),
            'event'            => 'update',
            'mode'             => 'mailing',
            'name'             => __FUNCTION__,
            'sender'           => 'sender@glpi.com',
            'sendername'       => 'Sender',
            'recipient'        => 'recipient@glpi.com',
            'recipientname'    => 'Recipient',
            'body_html'        => $body_html,
            'body_text'        => 'text',
            'attach_documents' => NotificationSetting::ATTACH_NO_DOCUMENT,
        ]);

        $transport = $this->createCapturingTransport();
        NotificationEventMailing::setMailer(new GLPIMailer($transport));
        NotificationEventMailing::send([$queued->fields]);
        NotificationEventMailing::setMailer(null);

        return $transport->sent_email;
    }

    public static function inlineImagesWithSameFilenameProvider(): iterable
    {
        yield 'documents found by tag' => [true];
        yield 'documents found by img[src] only' => [false];
    }

    #[DataProvider('inlineImagesWithSameFilenameProvider')]
    public function testInlineImagesWithSameFilenameHaveDistinctContentIds(bool $link_documents): void
    {
        $this->login();

        $computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $doc_1 = $this->createImageDocument('image001.png');
        $doc_2 = $this->createImageDocument('image001.png');

        $body_html = '';
        foreach ([$doc_1, $doc_2] as $document) {
            if ($link_documents) {
                $this->createItem(Document_Item::class, [
                    'documents_id' => $document->getID(),
                    'itemtype'     => Computer::class,
                    'items_id'     => $computer->getID(),
                ]);
            }
            $body_html .= '<p><img src="/front/document.send.php?docid=' . $document->getID() . '" alt="' . $document->fields['tag'] . '" /></p>';
        }

        $email = $this->sendHtmlNotification($computer, $body_html);

        // Each `cid:` reference must target its own document content
        $this->assertSame(2, preg_match_all('/src="cid:([^"]+)"/', $email->getHtmlBody(), $matches));
        $cids = $matches[1];
        $this->assertCount(2, array_unique($cids));

        $parts_by_name = [];
        foreach ($email->getAttachments() as $attachment) {
            $parts_by_name[$attachment->getName()] = $attachment;
        }
        foreach ([$doc_1, $doc_2] as $index => $document) {
            $this->assertArrayHasKey($cids[$index], $parts_by_name);
            $this->assertSame(
                file_get_contents(GLPI_DOC_DIR . '/' . $document->fields['filepath']),
                $parts_by_name[$cids[$index]]->getBody()
            );
        }
    }

    public function testInlineImageMatchingTagIsEmbeddedOnce(): void
    {
        $this->login();

        $computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $document = $this->createImageDocument();
        $this->createItem(Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => Computer::class,
            'items_id'     => $computer->getID(),
        ]);

        // Document matches both its tag and an `img[src]` reference
        $email = $this->sendHtmlNotification(
            $computer,
            '<p><img src="/front/document.send.php?docid=' . $document->getID() . '" alt="' . $document->fields['tag'] . '" /></p>'
        );

        $this->assertCount(1, $email->getAttachments());
    }

    public static function unreadableImageSizeProvider(): iterable
    {
        // JPEG truncated after its APP0 segment: detected as an image, but getimagesize() fails
        $truncated_jpeg = base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAA=');
        // PNG header declaring a 0x0 size: getimagesize() returns zero dimensions
        $zero_size_png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 0, 0) . "\x08\x02\x00\x00\x00" . pack('N', 0);

        // A single dimension triggers the computation of the other one from the image size
        yield 'width only' => ['width="10"', $truncated_jpeg];
        // Both dimensions trigger a resize, which reads the image size
        yield 'width and height' => ['width="10" height="10"', $truncated_jpeg];
        yield 'width only, zero size' => ['width="10"', $zero_size_png];
        yield 'height only, zero size' => ['height="10"', $zero_size_png];
    }

    #[DataProvider('unreadableImageSizeProvider')]
    public function testInlineImageWithUnreadableSizeIsEmbedded(string $dimensions, string $image_contents): void
    {
        $this->login();

        $computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $document = $this->createImageDocument();

        file_put_contents(GLPI_DOC_DIR . '/' . $document->fields['filepath'], $image_contents);

        $email = $this->sendHtmlNotification(
            $computer,
            '<p><img src="/front/document.send.php?docid=' . $document->getID() . '" ' . $dimensions . ' /></p>'
        );

        $this->assertCount(1, $email->getAttachments());
        $this->assertStringContainsString('src="cid:', $email->getHtmlBody());
    }

    public static function rotatedPhotoDimensionsProvider(): iterable
    {
        yield 'width only' => ['width="60"', [60, 30]];
        yield 'height only' => ['height="30"', [60, 30]];
        yield 'width and height' => ['width="60" height="30"', [60, 30]];
        yield 'displayed size' => ['width="120" height="60"', null];
        yield 'displayed width' => ['width="120"', null];
    }

    /**
     * @param array{0: int, 1: int}|null $expected_size Null when the original file is expected
     */
    #[RequiresPhpExtension('exif')]
    #[DataProvider('rotatedPhotoDimensionsProvider')]
    public function testInlineRotatedPhotoKeepsItsDisplayedOrientation(string $dimensions, ?array $expected_size): void
    {
        $this->login();

        $computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);

        // Stored as 60x120 with an EXIF orientation of 6: browsers display it as 120x60.
        // The unique suffix prevents reusing a picture resized by a previous run.
        $contents = file_get_contents(FIXTURE_DIR . '/uploads/rotated.jpg') . uniqid('', true);
        $filename = uniqid('glpitest_', true) . '.jpg';
        file_put_contents(GLPI_TMP_DIR . '/' . $filename, $contents);
        $document = $this->createItem(Document::class, [
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            '_filename'   => [$filename],
        ]);

        $email = $this->sendHtmlNotification(
            $computer,
            '<p><img src="/front/document.send.php?docid=' . $document->getID() . '" ' . $dimensions . ' /></p>'
        );

        $this->assertCount(1, $email->getAttachments());
        $embedded = $email->getAttachments()[0]->getBody();
        if ($expected_size === null) {
            $this->assertSame($contents, $embedded);
        } else {
            $this->assertSame($expected_size, array_slice(getimagesizefromstring($embedded), 0, 2));
        }
    }

    /**
     * Simulates upload of a random PNG image and return its filename.
     */
    private function createUploadedImage(string $prefix): string
    {
        $filename = $prefix . uniqid('glpitest_', true) . '.png';

        $image = imagecreate(100, 100);
        $this->assertInstanceOf(GdImage::class, $image);
        $this->assertIsInt(imagecolorallocate($image, rand(0, 255), rand(0, 255), rand(0, 255)));
        $this->assertTrue(imagepng($image, GLPI_TMP_DIR . '/' . $filename));

        return $filename;
    }

    /**
     * Data provider for the testEntityRestriction case
     *
     * @return iterable
     */
    protected function testEntityRestrictionProvider(): iterable
    {
        global $DB, $CFG_GLPI;

        // Test users
        [$user_root, $user_sub] = $this->createItems(User::class, [
            [
                'name'         => "User_root_entity",
                '_useremails'  => [-1 => "user_root@teclib.com"],
                '_entities_id' => $this->getTestRootEntity(true),
                '_profiles_id' => 4,                                // Super admin
            ],
            [
                'name'         => "User_sub_entity",
                '_useremails'  => [-1 => "user_sub@teclib.com"],
                '_entities_id' => getItemByTypeName('Entity', '_test_child_1', true),
                '_profiles_id' => 4, // Super admin
            ],
        ]);

        // Put all our tests user into a single group so its easy to add them as
        // recipient of the test notification
        $group = $this->createItem(Group::class, [
            'name'        => "testEntityRestriction_group",
            'entities_id' => $this->getTestRootEntity(true),
            'is_recursive' => true,
        ]);
        $this->createItems(Group_User::class, [
            [
                'users_id'  => $user_root->getID(),
                'groups_id' => $group->getID(),
            ],
            [
                'users_id'  => $user_sub->getID(),
                'groups_id' => $group->getID(),
            ],
        ]);

        // Set up notifications
        $DB->update(Notification::getTable(), ['is_active' => 0], [new QueryExpression('true')]);
        $active_notification = countElementsInTable(Notification::getTable(), ['is_active' => 1]);
        $this->assertEquals(0, $active_notification);

        // Enable notification
        $CFG_GLPI['notifications_mailing'] = true;
        $CFG_GLPI['use_notifications'] = true;

        // Find the "Contract end" notification and enable it
        $notification = getItemByTypeName(Notification::class, "Contract End");
        $this->updateItem(Notification::class, $notification->getID(), ['is_active' => 1]);

        // Clear any exisiting target then set our group target
        $DB->delete(NotificationTarget::getTable(), ['notifications_id' => $notification->getID()]);
        $this->createItem(NotificationTarget::class, [
            'notifications_id' => $notification->getID(),
            'items_id'         => $group->getID(),
            'type'             => Notification::GROUP_TYPE,
        ]);

        // First test case: contract in the root entity with no recursion
        // It should only be visible for the first user
        $contract_root = $this->createItem('Contract', [
            'name'         => 'Contact',
            'entities_id'  => $this->getTestRootEntity(true),
            'is_recursive' => false,
        ]);
        yield [$contract_root, ["user_root@teclib.com"]];

        // Second test case: contract in the root entity with recursion
        // It should be visible for our two users
        $contract_root_and_children = $this->createItem('Contract', [
            'name'         => 'Contact',
            'entities_id'  => $this->getTestRootEntity(true),
            'is_recursive' => true,
        ]);
        yield [$contract_root_and_children, ["user_root@teclib.com", "user_sub@teclib.com"]];
    }

    /**
     * Test that entity restriction are applied correctly for notifications (a
     * user should only receive notification on items he is allowed to see)
     *
     * @return void
     */
    public function testEntityRestriction(): void
    {
        global $DB;
        $this->login();

        $provider = $this->testEntityRestrictionProvider();
        foreach ($provider as $row) {
            [$contract, $expected_queue] = $row;

            // Clear notification queue
            $DB->delete(QueuedNotification::getTable(), [new QueryExpression('true')]);
            $queue_size = countElementsInTable(QueuedNotification::getTable());
            $this->assertEquals(0, $queue_size);

            // Raise fake notification
            NotificationEvent::raiseEvent('end', $contract, [
                'entities_id' => $this->getTestRootEntity(true),
                'items' => [
                    [
                        'id' => $contract->getID(),
                        'name' => $contract->fields['name'],
                        'num' => $contract->fields['num'],
                        'comment' => $contract->fields['comment'],
                        'accounting_number' => $contract->fields['accounting_number'],
                        'contracttypes_id' => $contract->fields['contracttypes_id'],
                        'states_id' => $contract->fields['states_id'],
                        'begin_date' => $contract->fields['begin_date'],
                        'duration' => $contract->fields['duration'],
                    ],
                ],
            ]);

            // Validate notification queue size
            $queue = (new QueuedNotification())->find();
            $emails = array_column($queue, 'recipient');
            sort($emails);
            sort($expected_queue);
            $this->assertEquals($expected_queue, $emails);
        }
    }

    public function testShowFormItemtypeFieldIsEditableWithoutConfigRight(): void
    {
        $this->login();
        $this->removeRightFromProfile('Super-Admin', Config::$rightname, UPDATE);

        $notification = new Notification();
        $this->assertTrue($notification->getFromDB(1));

        // Act
        ob_start();
        $notification->showForm(1);
        $output = ob_get_clean();

        $this->assertMatchesRegularExpression(
            '/<select[^>]*id=\'dropdown_itemtype\d+\'/',
            $output
        );
    }

    public function testItemMatchFilterReturnsFalseWhenIndexNameHasNoSearchOption(): void
    {
        $this->login();
        $entity_id = $this->getTestRootEntity(only_id: true);

        $notification = $this->createItem(Notification::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $entity_id,
            'itemtype'    => NetworkPortEthernet::class,
            'event'       => 'new',
            'is_active'   => 1,
        ]);
        $this->createItem(CriteriaFilter::class, [
            'itemtype'        => Notification::class,
            'items_id'        => $notification->getID(),
            'search_itemtype' => NetworkPortEthernet::class,
            'search_criteria' => json_encode([
                [
                    'link'       => 'AND',
                    'field'      => 'view',
                    'searchtype' => 'contains',
                    'value'      => '',
                ],
            ]),
        ], ['search_criteria']);

        $computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $entity_id,
        ]);
        $port = $this->createItem(NetworkPort::class, [
            'itemtype'           => Computer::class,
            'items_id'           => $computer->getID(),
            'entities_id'        => $entity_id,
            'instantiation_type' => NetworkPortEthernet::class,
            'speed'              => 1000,
            '_create_children'   => true,
        ], ['speed']);
        $ethernet = new NetworkPortEthernet();
        $this->assertTrue($ethernet->getFromDBByCrit(['networkports_id' => $port->getID()]));

        $this->assertFalse($notification->itemMatchFilter($ethernet));
        $this->hasPhpLogRecordThatContains(
            'Could not find networkports_id option for itemtype NetworkPortEthernet. Cannot use FilterableTrait on this itemtype.',
            LogLevel::WARNING
        );
    }
}
