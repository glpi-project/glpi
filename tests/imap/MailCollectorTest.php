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

use Config;
use DirectoryTree\ImapEngine\FolderInterface;
use Glpi\Mail\Imap\ImapProtocol;
use Glpi\Mail\Imap\Mailbox;
use Glpi\Plugin\Hooks;
use Glpi\Socket;
use Glpi\Tests\DbTestCase;
use ITILFollowup;
use NotificationTarget;
use NotificationTargetSoftwareLicense;
use NotificationTargetTicket;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use SoftwareLicense;
use Ticket;
use ZBateson\MailMimeParser\IMessage;

use function Safe\ob_get_clean;
use function Safe\ob_start;

class MailCollectorTest extends DbTestCase
{
    private $collector;
    private $mailgate_id;

    public function testGetEmpty()
    {
        $instance = new \MailCollector();
        $this->assertSame([], $instance->fields);

        $this->assertTrue($instance->getEmpty());
        $this->assertSame(
            [
                'id'                   => '',
                'name'                 => '',
                'host'                 => '',
                'login'                => '',
                'filesize_max'         => '2097152',
                'is_active'            => 1,
                'date_mod'             => '',
                'comment'              => '',
                'passwd'               => '',
                'accepted'             => '',
                'refused'              => '',
                'errors'               => '',
                'use_mail_date'        => '',
                'date_creation'        => '',
                'requester_field'      => '',
                'add_to_to_observer'   => '',
                'add_cc_to_observer'   => '',
                'collect_only_unread'  => '',
                'create_user_from_email' => '',
                'last_collect_date'    => '',
            ],
            $instance->fields
        );
    }

    public static function subjectProvider()
    {
        return [
            [
                'raw'       => 'This is a subject',
                'expected'  => 'This is a subject',
            ], [
                'raw'       => "With a \ncarriage return",
                'expected'  => "With a \ncarriage return",
            ], [
                'raw'       => 'We have a problem, <strong>URGENT</strong>',
                'expected'  => 'We have a problem, <strong>URGENT</strong>',
            ], [ //dunno why...
                'raw'       => 'Subject with =20 character',
                'expected'  => "Subject with \n character",
            ], [
                'raw'       => str_repeat('A', 300),
                'expected'  => str_repeat('A', 255),
            ], [
                // Subject containing invalid UTF-8 sequences, that would be rejected by the DB server.
                // See https://github.com/glpi-project/glpi/issues/25325
                'raw'       => "Probl\xE8me sur l'imprimante",
                'expected'  => "Problème sur l'imprimante",
            ],
        ];
    }

    #[DataProvider('subjectProvider')]
    public function testCleanSubject($raw, $expected)
    {
        $instance = new \MailCollector();
        $this->assertSame($expected, $instance->cleanSubject($raw));
    }

    public function testPrepareInput()
    {
        $_SESSION['glpicronuserrunning'] = 'cron_phpunit';
        $instance = new \MailCollector();

        $oinput = [
            'mail_server' => 'test',
            'server_type' => '/imap',
            'passwd'    => 'Ph34r',
            'is_active' => true,
        ];

        $prepared = $instance->prepareInput($oinput, 'add');
        $this->assertIsArray($prepared);
        $this->assertTrue($prepared['is_active']);
        $this->assertNotEquals($oinput['passwd'], $prepared['passwd']);

        //empty password means no password.
        $oinput = [
            'mail_server' => 'test',
            'server_type' => '/imap',
            'passwd'    => '',
            'is_active' => true,
        ];

        $this->assertSame(
            [
                'mail_server' => 'test',
                'server_type' => '/imap',
                'is_active' => true,
                'host' => '{test/imap}',
            ],
            $instance->prepareInput($oinput, 'add')
        );

        //manage host
        $oinput = [
            'mail_server' => 'mail.example.com',
            'server_type' => '/imap',
        ];

        $this->assertSame(
            ['mail_server' => 'mail.example.com', 'server_type' => '/imap', 'host' => '{mail.example.com/imap}'],
            $instance->prepareInput($oinput, 'add')
        );

        //manage host
        $oinput = [
            'mail_server'     => 'mail.example.com',
            'server_type' => '/imap',
            'server_port'     => 143,
            'server_mailbox'  => 'bugs',
        ];

        $this->assertSame(
            [
                'mail_server'      => 'mail.example.com',
                'server_type' => '/imap',
                'server_port'      => 143,
                'server_mailbox'   => 'bugs',
                'host'             => '{mail.example.com:143/imap}bugs',
            ],
            $instance->prepareInput($oinput, 'add')
        );

        $oinput = [
            'mail_server' => 'mail.example.com',
            'server_type' => '/imap',
            'passwd'          => 'Ph34r',
            '_blank_passwd'   => true,
        ];
        $this->assertSame(
            [
                'mail_server' => 'mail.example.com',
                'server_type' => '/imap',
                'passwd' => '',
                '_blank_passwd' => true,
                'host' => '{mail.example.com/imap}',
            ],
            $instance->prepareInputForUpdate($oinput)
        );

        unset($_SESSION['glpicronuserrunning']);
        $this->assertFalse($instance->prepareInput(['mail_server' => '', 'server_type' => '/imap']));
        $this->hasSessionMessages(ERROR, [
            'Mandatory fields are not filled. Please correct: Server',
        ]);

        $this->assertFalse($instance->prepareInput(['mail_server' => 'test', 'server_type' => '']));
        $this->hasSessionMessages(ERROR, [
            'Mandatory fields are not filled. Please correct: Connection options',
        ]);

        $this->assertFalse($instance->prepareInput([]));
        $this->hasSessionMessages(ERROR, [
            'Mandatory fields are not filled. Please correct: Server, Connection options',
        ]);
    }

    public function testShowFormWarnsAboutPopProtocol(): void
    {
        global $DB;

        $this->login();

        // POP items cannot be created anymore, insert it as it would exist after the migration
        $DB->insert(\MailCollector::getTable(), [
            'name'      => 'pop-collector',
            'host'      => '{pop.example.org:110/pop}',
            'is_active' => 0,
        ]);
        $pop_collector_id = $DB->insertId();
        $imap_collector = $this->createItem(\MailCollector::class, [
            'name' => 'imap-collector',
            'host' => '{imap.example.org/imap/novalidate-cert}',
        ]);

        $warning = 'This mails receiver uses the POP protocol, which is no longer supported.';

        $collector = new \MailCollector();
        $this->assertTrue($collector->getFromDB($pop_collector_id));
        ob_start();
        $collector->showForm($pop_collector_id);
        $this->assertStringContainsString($warning, ob_get_clean());

        ob_start();
        $imap_collector->showForm($imap_collector->getID());
        $this->assertStringNotContainsString($warning, ob_get_clean());
    }

    public function testCounts()
    {
        $_SESSION['glpicronuserrunning'] = 'cron_phpunit';
        $instance = new \MailCollector();

        $this->assertEquals(0, $instance->countActiveCollectors());
        $this->assertEquals(0, $instance->countCollectors(true));
        $this->assertEquals(0, $instance->countCollectors());

        //Add an active collector
        $nid = (int) $instance->add([
            'name'      => 'Maille name',
            'mail_server' => 'test',
            'server_type' => '/imap',
            'is_active' => true,
        ]);
        $this->assertGreaterThan(0, $nid);

        $this->assertEquals(1, $instance->countActiveCollectors());
        $this->assertEquals(1, $instance->countCollectors(true));
        $this->assertEquals(1, $instance->countCollectors());

        $this->assertTrue(
            $instance->update([
                'id'        => $instance->fields['id'],
                'is_active' => false,
            ])
        );

        $this->assertEquals(0, $instance->countActiveCollectors());
        $this->assertEquals(0, $instance->countCollectors(true));
        $this->assertEquals(1, $instance->countCollectors());
    }

    public static function messageIdHeaderProvider()
    {
        $root_ent_id = getItemByTypeName('Entity', '_test_root_entity', true);

        $uuid = Config::getUuid('notification');

        $time = time();
        $rand = rand();
        $uname = 'localhost';

        yield 'invalid message-id header' => [
            'message_id'                => 'donotknow',
            'is_self_itil_notification' => false,
            'values'                    => null,
        ];

        yield 'GLPI < 10.0.0 ticket notification' => [
            'message_id'                => "GLPI-150.{$time}.{$rand}@{$uname}",
            'is_self_itil_notification' => true,
            'values'                    => [
                'uuid'     => null,
                'itemtype' => 'Ticket',
                'items_id' => 150,
                'event'    => null,
            ],
        ];

        yield 'GLPI < 10.0.0 software licence notification' => [
            'message_id'                => "GLPI-SoftwareLicence-1.{$time}.{$rand}@{$uname}",
            'is_self_itil_notification' => false,
            'values'                    => [
                'uuid'     => null,
                'itemtype' => 'SoftwareLicence',
                'items_id' => 1,
                'event'    => null,
            ],
        ];

        yield 'GLPI < 10.0.0 notification with no object relation' => [
            'message_id'                => "GLPI.{$time}.{$rand}@{$uname}",
            'is_self_itil_notification' => false,
            'values'                    => [
                'uuid'     => null,
                'itemtype' => null,
                'items_id' => null,
                'event'    => null,
            ],
        ];

        yield 'GLPI >= 10.0.0 < 10.0.7 ticket notification' => [
            'message_id'                => "GLPI_{$uuid}-Ticket-12.{$time}.{$rand}@{$uname}",
            'is_self_itil_notification' => true,
            'values'                    => [
                'uuid'     => $uuid,
                'itemtype' => 'Ticket',
                'items_id' => 12,
                'event'    => null,
            ],
        ];

        yield 'GLPI >= 10.0.0 < 10.0.7 ticket notification from another GLPI instance' => [
            'message_id'                => "GLPI_notmyuuid-Ticket-12.{$time}.{$rand}@{$uname}",
            'is_self_itil_notification' => false,
            'values'                    => [
                'uuid'     => 'notmyuuid',
                'itemtype' => 'Ticket',
                'items_id' => 12,
                'event'    => null,
            ],
        ];

        yield 'GLPI >= 10.0.0 < 10.0.7 software licence notification' => [
            'message_id'                => "GLPI_{$uuid}-SoftwareLicense-23.{$time}.{$rand}@{$uname}",
            'is_self_itil_notification' => false,
            'values'                    => [
                'uuid'     => $uuid,
                'itemtype' => 'SoftwareLicense',
                'items_id' => 23,
                'event'    => null,
            ],
        ];

        yield 'GLPI >= 10.0.0 < 10.0.7 notification with no object relation' => [
            'message_id'                => "GLPI_{$uuid}.{$time}.{$rand}@{$uname}",
            'is_self_itil_notification' => false,
            'values'                    => [
                'uuid'     => $uuid,
                'itemtype' => null,
                'items_id' => null,
                'event'    => null,
            ],
        ];

        yield 'GLPI >= 10.0.7 ticket notification' => [
            'message_id'                => (new NotificationTargetTicket($root_ent_id, 'test_event', getItemByTypeName('Ticket', '_ticket01')))->getMessageID(),
            'is_self_itil_notification' => true,
            'values'                    => [
                'uuid'     => $uuid,
                'itemtype' => 'Ticket',
                'items_id' => getItemByTypeName('Ticket', '_ticket01', true),
                'event'    => 'test_event',
            ],
        ];

        yield 'GLPI >= 10.0.7 ticket notification from another GLPI instance' => [
            'message_id'                => "GLPI_notmyuuid-Ticket-1/new.{$time}.{$rand}@{$uname}",
            'is_self_itil_notification' => false,
            'values'                    => [
                'uuid'     => 'notmyuuid',
                'itemtype' => 'Ticket',
                'items_id' => 1,
                'event'    => 'new',
            ],
        ];

        yield 'GLPI >= 10.0.7 software licence notification' => [
            'message_id'                => (new NotificationTargetSoftwareLicense($root_ent_id, 'myevent', getItemByTypeName('SoftwareLicense', '_test_softlic_1')))->getMessageID(),
            'is_self_itil_notification' => false,
            'values'                    => [
                'uuid'     => $uuid,
                'itemtype' => 'SoftwareLicense',
                'items_id' => getItemByTypeName('SoftwareLicense', '_test_softlic_1', true),
                'event'    => 'myevent',
            ],
        ];

        yield 'GLPI >= 10.0.7 base notification' => [
            'message_id'                => (new NotificationTarget())->getMessageID(),
            'is_self_itil_notification' => false,
            'values'                    => [
                'uuid'     => $uuid,
                'itemtype' => null,
                'items_id' => null,
                'event'    => 'none',
            ],
        ];
    }

    #[DataProvider('messageIdHeaderProvider')]
    public function testIsItilNotificationFromSelf(string $message_id, bool $is_self_itil_notification, ?array $values)
    {
        $instance = new \MailCollector();

        $message = $this->buildMessage(['Message-Id' => $message_id]);

        $this->assertEquals($is_self_itil_notification, $this->callPrivateMethod($instance, 'isItilNotificationFromSelf', $message));
    }

    #[DataProvider('messageIdHeaderProvider')]
    public function testExtractValuesFromRefHeader(string $message_id, bool $is_self_itil_notification, ?array $values)
    {
        $instance = new \MailCollector();

        $this->assertEquals($values, $this->callPrivateMethod($instance, 'extractValuesFromRefHeader', $message_id));
    }

    public static function itemReferenceHeaderProvider()
    {
        $root_ent_id = getItemByTypeName('Entity', '_test_root_entity', true);

        $ticket_id = getItemByTypeName('Ticket', '_ticket01', true);
        $padded_ticket_id = sprintf('%07d', $ticket_id);
        $ticket_notif = new NotificationTargetTicket($root_ent_id, 'test_event', getItemByTypeName('Ticket', '_ticket01'));

        $soft_id   = getItemByTypeName('SoftwareLicense', '_test_softlic_1', true);
        $soft_notif = new NotificationTargetSoftwareLicense($root_ent_id, 'test_event', getItemByTypeName('SoftwareLicense', '_test_softlic_1'));

        $socket_id   = getItemByTypeName(Socket::class, '_socket01', true);

        $uuid = Config::getUuid('notification');

        $time1 = time() - 548;
        $time2 = $time1 - 1567;
        $rand1 = rand();
        $rand2 = rand();
        $uname1 = 'localhost';
        $uname2 = 'mail.glpi-project.org';

        return [
            // invalid headers
            [
                'headers'           => [
                    'in-reply-to' => 'notavalidvalue',
                    'references'  => 'donotknow',
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => true,
            ],
            // Message-Id generated by GLPI < 10.0.0 - found item
            [
                'headers'           => [
                    'in-reply-to' => "GLPI-{$ticket_id}.{$time1}.{$rand1}@{$uname1}",
                ],
                'expected_itemtype' => Ticket::class,
                'expected_items_id' => $ticket_id,
                'accepted'          => true,
            ],
            [
                'headers'           => [
                    'references'  => "GLPI-{$ticket_id}.{$time1}.{$rand1}@{$uname2}",
                ],
                'expected_itemtype' => Ticket::class,
                'expected_items_id' => $ticket_id,
                'accepted'          => true,
            ],
            // Message-Id generated by GLPI < 10.0.0 - invalid items_id
            [
                'headers'           => [
                    'in-reply-to' => "GLPI-9999999.{$time2}.{$rand2}@{$uname1}",
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => true,
            ],
            // Message-Id generated by GLPI < 10.0.0 - found item
            [
                'headers'           => [
                    'in-reply-to' => "GLPI-SoftwareLicense-{$soft_id}.{$time1}.{$rand2}@{$uname2}",
                ],
                'expected_itemtype' => SoftwareLicense::class,
                'expected_items_id' => $soft_id,
                'accepted'          => true,
            ],
            // Message-Id generated by GLPI < 10.0.0 - invalid itemtype
            [
                'headers'           => [
                    'references'  => "GLPI-UnknownType-{$soft_id}.{$time2}.{$rand2}@{$uname1}",
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => true,
            ],
            // Message-Id generated by GLPI < 10.0.0 - invalid items_id
            [
                'headers'           => [
                    'references'  => "GLPI-SoftwareLicense-9999999.{$time1}.{$rand1}@{$uname2}",
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => true,
            ],
            // Message-Id generated by GLPI >= 10.0.0 < 10.0.7 - found item
            [
                'headers'           => [
                    'in-reply-to' => $ticket_notif->getMessageID(),
                ],
                'expected_itemtype' => Ticket::class,
                'expected_items_id' => $ticket_id,
                'accepted'          => true,
            ],
            [
                'headers'           => [
                    'references'  => $soft_notif->getMessageID(),
                ],
                'expected_itemtype' => SoftwareLicense::class,
                'expected_items_id' => $soft_id,
                'accepted'          => true,
            ],
            [
                'headers'           => [
                    'in-reply-to' => 'notavalidvalue',
                    'references'  => $soft_notif->getMessageID(),
                ],
                'expected_itemtype' => SoftwareLicense::class,
                'expected_items_id' => $soft_id,
                'accepted'          => true,
            ],
            [
                'headers'           => [
                    'in-reply-to' => $soft_notif->getMessageID(),
                    'references'  => 'donotknow',
                ],
                'expected_itemtype' => SoftwareLicense::class,
                'expected_items_id' => $soft_id,
                'accepted'          => true,
            ],
            // Message-Id generated by GLPI >= 10.0.0 < 10.0.7 - invalid itemtype
            [
                'headers'           => [
                    'references'  => "GLPI_{$uuid}-UnknownType-{$ticket_id}.{$time2}.{$rand2}@{$uname1}",
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => true,
            ],
            // Message-Id generated by GLPI >= 10.0.0 < 10.0.7 - invalid items_id
            [
                'headers'           => [
                    'references'  => "GLPI_{$uuid}-Ticket-9999999.{$time1}.{$rand1}@{$uname1}",
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => true,
            ],
            // Message-Id generated by GLPI >= 10.0.0 < 10.0.7 - uuid from another GLPI instance
            [
                'headers'           => [
                    'in-reply-to' => "GLPI_notmyuuid-Ticket-{$ticket_id}.{$time1}.{$rand1}@{$uname2}",
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => false,
            ],
            [
                'headers'           => [
                    'references'  => "GLPI_notmyuuid-Ticket-{$ticket_id}.{$time2}.{$rand2}@{$uname1}",
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => false,
            ],
            // References generated by GLPI 10.0.7+ - found item, reference event
            [
                'headers'           => [
                    'references'  => "GLPI_{$uuid}-Ticket-{$ticket_id}/new@{$uname1}",
                ],
                'expected_itemtype' => Ticket::class,
                'expected_items_id' => $ticket_id,
                'accepted'          => true,
            ],
            // References generated by GLPI 10.0.7+ - found item (with namespace), reference event
            [
                'headers'           => [
                    'references'  => "GLPI_{$uuid}-Glpi-Socket-{$socket_id}/new@{$uname1}",
                ],
                'expected_itemtype' => Socket::class,
                'expected_items_id' => $socket_id,
                'accepted'          => true,
            ],
            // References generated by GLPI 10.0.7+ - found item, other event
            [
                'headers'           => [
                    'references'  => "GLPI_{$uuid}-Ticket-{$ticket_id}/update.{$time1}.{$rand1}@{$uname1}",
                ],
                'expected_itemtype' => Ticket::class,
                'expected_items_id' => $ticket_id,
                'accepted'          => true,
            ],
            // References generated by GLPI 10.0.7+ - found item (with namespace), other event
            [
                'headers'           => [
                    'references'  => "GLPI_{$uuid}-Glpi-Socket-{$socket_id}/update.{$time1}.{$rand1}@{$uname1}",
                ],
                'expected_itemtype' => Socket::class,
                'expected_items_id' => $socket_id,
                'accepted'          => true,
            ],
            // References generated by GLPI 10.0.7+ - invalid itemtype
            [
                'headers'           => [
                    'references'  => "GLPI_{$uuid}-UnknownType-{$ticket_id}/update@{$uname1}",
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => true,
            ],
            // References generated by GLPI 10.0.7+ - invalid items_id
            [
                'headers'           => [
                    'references'  => "GLPI_{$uuid}-Ticket-9999999/new@{$uname1}",
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => true,
            ],
            // References generated by GLPI 10.0.7+ - uuid from another GLPI instance
            [
                'headers'           => [
                    'references'  => "GLPI_notmyuuid-Ticket-{$ticket_id}.{$time2}.{$rand2}@{$uname1}",
                ],
                'expected_itemtype' => null,
                'expected_items_id' => null,
                'accepted'          => false,
            ],
            // Subject fallback - single GLPI tag, foreign `[Ticket#...]` (no space) ignored
            [
                'headers'           => [
                    'subject' => "Re: [GLPI #{$padded_ticket_id}] [Ticket#2026072803024161] Foo",
                ],
                'expected_itemtype' => Ticket::class,
                'expected_items_id' => $ticket_id,
                'accepted'          => true,
            ],
            // Subject fallback - a too-short foreign `[Case #4711]` reference is ignored (< 7 digits)
            [
                'headers'           => [
                    'subject' => "[Case #4711] Re: [GLPI #{$padded_ticket_id}] Foo",
                ],
                'expected_itemtype' => Ticket::class,
                'expected_items_id' => $ticket_id,
                'accepted'          => true,
            ],
            // Subject fallback - multiple matches: the configured tag (GLPI) wins over a foreign one
            [
                'headers'           => [
                    'subject' => "[Foreign #1234567] Re: [GLPI #{$padded_ticket_id}] Foo",
                ],
                'expected_itemtype' => Ticket::class,
                'expected_items_id' => $ticket_id,
                'accepted'          => true,
            ],
            // Subject fallback - multiple matches, none with a known tag: falls back to the last one
            [
                'headers'           => [
                    'subject' => "[Foreign #7777777] Re: [Unknown #{$padded_ticket_id}] Foo",
                ],
                'expected_itemtype' => Ticket::class,
                'expected_items_id' => $ticket_id,
                'accepted'          => true,
            ],
        ];
    }

    #[DataProvider('itemReferenceHeaderProvider')]
    public function testGetItemFromHeader(
        array $headers,
        ?string $expected_itemtype,
        ?int $expected_items_id,
        bool $accepted
    ) {
        $instance = new \MailCollector();

        $message = $this->buildMessage($headers);

        $item = $instance->getItemFromHeaders($message);

        if ($expected_itemtype === null) {
            $this->assertNull($item);
        } else {
            $this->assertInstanceOf($expected_itemtype, $item);
            $this->assertEquals($expected_items_id, $item->getId());
        }
    }

    #[DataProvider('itemReferenceHeaderProvider')]
    public function testIsResponseToMessageSentByAnotherGlpi(
        array $headers,
        ?string $expected_itemtype,
        ?int $expected_items_id,
        bool $accepted
    ) {
        $instance = new \MailCollector();

        $message = $this->buildMessage($headers);

        $this->assertEquals(!$accepted, $instance->isResponseToMessageSentByAnotherGlpi($message));
    }

    /**
     * Build a message with given headers.
     *
     * @param array<string, string> $headers
     */
    private function buildMessage(array $headers): IMessage
    {
        $raw = '';
        foreach ($headers as $name => $value) {
            $raw .= $name . ': ' . $value . "\r\n";
        }
        $raw .= "\r\nMessage contents...\r\n";

        return \MailCollector::parseMessage($raw);
    }

    private function doConnect()
    {
        if (null === $this->collector) {
            $collector = new \MailCollector();
            $this->collector = $collector;
        } else {
            $collector = $this->collector;
        }

        $this->mailgate_id = (int) $collector->add([
            'name'                  => 'testuser',
            'login'                 => 'testuser',
            'is_active'             => true,
            'passwd'                => 'applesauce',
            'mail_server'           => 'dovecot',
            'server_type'           => '/imap',
            'server_port'           => 143,
            'server_ssl'            => '',
            'server_cert'           => '/novalidate-cert',
            'add_to_to_observer'    => 1,
            'add_cc_to_observer'    => 1,
            'collect_only_unread'   => 1,
            'requester_field'       => \MailCollector::REQUESTER_FIELD_REPLY_TO,
        ]);

        $this->assertGreaterThan(0, $this->mailgate_id);

        $this->assertTrue($collector->getFromDB($this->mailgate_id));
        $this->assertSame('{dovecot:143/imap/novalidate-cert}', $collector->fields['host']);
        $collector->connect();
        $this->assertEquals(0, $collector->fields['errors']);
    }

    public function testCollect()
    {
        global $DB;
        $_SESSION['glpicronuserrunning'] = 'cron_phpunit';

        // Force notification_uuid
        Config::setConfigurationValues('core', ['notification_uuid' => 't3StN0t1f1c4tiOnUUID']);

        //assign email to user
        $nuid = getItemByTypeName('User', 'normal', true);
        $uemail = new \UserEmail();
        $this->assertGreaterThan(
            0,
            (int) $uemail->add([
                'users_id'     => $nuid,
                'is_default'   => 1,
                'email'        => 'normal@glpi-project.org',
            ])
        );
        $tuid = getItemByTypeName('User', 'tech', true);
        $this->assertGreaterThan(
            0,
            (int) $uemail->add([
                'users_id'     => $tuid,
                'is_default'   => 1,
                'email'        => 'tech@glpi-project.org',
            ])
        );

        // Existing actors of ticket 101 for 04.6-ticket-followup-with-cc.eml
        $post_only_id = getItemByTypeName('User', 'post-only', true);
        $this->createItem(\UserEmail::class, [
            'users_id'   => $post_only_id,
            'is_default' => 1,
            'email'      => 'post-only@glpi-project.org',
        ]);
        $this->createItem(\Ticket_User::class, [
            'tickets_id' => 101,
            'users_id'   => $post_only_id,
            'type'       => \CommonITILActor::OBSERVER,
        ]);
        $test_user_id = getItemByTypeName('User', TU_USER, true);
        $this->createItem(\Ticket_User::class, [
            'tickets_id' => 101,
            'users_id'   => $test_user_id,
            'type'       => \CommonITILActor::REQUESTER,
        ]);

        // Hack to allow documents named "1234567890", "1234567890_2", ... (cf 28-multiple-attachments-no-extension.eml)
        $doctype = new \DocumentType();
        $this->assertGreaterThan(
            0,
            $doctype->add([
                'name'   => 'Type test',
                'ext'    => '/^1234567890(_\d+)?$/',
            ])
        );

        // Create supplier for 51-supplier-reply.eml test and assign to existing ticket 100
        $supplier_id = $this->createItem(\Supplier::class, [
            'name' => 'Test Supplier',
            'email' => 'supplier@glpi-project.org',
            'entities_id' => 0,
        ])->getID();

        $this->createItem(\Supplier_Ticket::class, [
            'tickets_id' => 100,
            'suppliers_id' => $supplier_id,
            'type' => \CommonITILActor::ASSIGN,
        ]);

        // Collect all mails
        $this->doConnect();
        $this->collector->maxfetch_emails = 1000; // Be sure to fetch all mails from test suite

        $msg = $this->collector->collect($this->mailgate_id);

        $total_count                     = count(glob(GLPI_ROOT . '/tests/emails-tests/*.eml'));
        $expected_refused_count          = 15;
        $expected_error_count            = 0;
        $expected_blacklist_count        = 1;
        $expected_expected_already_seen  = 0;

        $this->assertSame(
            sprintf(
                'Number of messages: available=%1$s, already imported=%2$d, retrieved=%3$s, refused=%4$s, errors=%5$s, blacklisted=%6$s',
                $total_count,
                $expected_expected_already_seen,
                $total_count - $expected_expected_already_seen,
                $expected_refused_count,
                $expected_error_count,
                $expected_blacklist_count
            ),
            $msg
        );

        // No message should be left in the mailbox: even the messages that cannot be imported have
        // to be moved out of the inbox, otherwise they would be fetched again on every collect, and
        // would prevent other collectors to be processed.
        // See https://github.com/glpi-project/glpi/issues/25325
        $this->assertSame(0, $this->collector->getTotalMails());

        // Check not imported emails
        $not_imported_specs = [
            [
                'subject' => 'Have a problem, can you help me?',
                'from'    => 'unknown@glpi-project.org',
                'to'      => 'unittests@glpi-project.org',
                'reason'  => \NotImportedEmail::USER_UNKNOWN,
            ],
            [
                'subject' => 'Test\'ed issue',
                'from'    => 'unknown@glpi-project.org',
                'to'      => 'unittests@glpi-project.org',
                'reason'  => \NotImportedEmail::USER_UNKNOWN,
            ],
            [
                // 17-malformed-email.eml - No sender, it is refused
                'subject' => 'This message is malformed',
                'from'    => '', // '' as value is not nullable in DB
                'to'      => '', // '' as value is not nullable in DB
                'reason'  => \NotImportedEmail::USER_UNKNOWN,
            ],
            [
                // Email without 'To:' header that is refused should not crash
                'subject' => 'Test email without To header that should be refused',
                'from'    => 'unknown@glpi-project.org',
                'to'      => '', // Empty string, not NULL
                'reason'  => \NotImportedEmail::USER_UNKNOWN,
            ],
            [
                // 50-all-invalid-addresses.eml - All addresses (From and CC) are invalid
                'subject' => '50 - Message with all invalid addresses',
                'from'    => '', // Empty string, From address is invalid
                'to'      => 'unittests@glpi-project.org',
                'reason'  => \NotImportedEmail::USER_UNKNOWN,
            ],
        ];
        $iterator = $DB->request(['FROM' => \NotImportedEmail::getTable()]);
        $this->assertCount(count($not_imported_specs), $iterator);

        $not_imported_values = [];
        foreach ($iterator as $data) {
            $not_imported_values[] = [
                'subject' => $data['subject'],
                'from'    => $data['from'],
                'to'      => $data['to'],
                'reason'  => $data['reason'],
            ];
            $this->assertSame($this->mailgate_id, $data['mailcollectors_id']);
        }
        $this->assertSame($not_imported_specs, $not_imported_values);

        // Check created tickets and their actors
        $long_subject = 'This email subject is designed to test how inboxes handle very long text. It contains exactly three hundred characters to check whether everything displays correctly, whether the text is truncated, or if the mail client handles maximum length properly 12345678901234567890';
        $long_subject_expected = substr($long_subject, 0, 255);
        $actors_specs = [
            // Mails having "tech" user as requester
            [
                'users_id'      => $tuid,
                'actor_type'    => \CommonITILActor::REQUESTER,
                'tickets_names' => [
                    'PHP fatal error',
                    'Ticket with observer',
                    'Re: [GLPI #0038927] Update - Issues with new Windows 10 machine',
                    'A message without to header',
                    'Ticket with multiple to',
                    'Re: [GLPI #0000001] Ticket from another GLPI',
                    'Message with multiple message IDs',
                ],
            ],
            // Mails having "normal" user as requester
            [
                'users_id'      => $nuid,
                'actor_type'    => \CommonITILActor::REQUESTER,
                'tickets_names' => [
                    'Test import mail avec emoticons 😃 unicode',
                    'Test images',
                    'Test\'ed issue',
                    'Test Email from Outlook',
                    'No contenttype',
                    'проверка',
                    'тест2',
                    'Inlined image with no Content-Disposition',
                    'This is a mail without subject.', // No subject = name is set using ticket contents
                    'Image tag splitted on multiple lines',
                    'Attachement having filename using RFC5987 (multiple lines)',
                    'Attachement having filename using RFC5987 (single line)',
                    'Mono-part HTML message',
                    '24.1 Test attachment with long multibyte filename',
                    '24.2 Test attachment with short multibyte filename',
                    '25 - Test attachment with invalid chars for OS',
                    '26 Illegal char in body',
                    '28 Multiple attachments no extension',
                    '30 - <GLPI> Special & chars',
                    '31 - HTML message without body',
                    '32 - HTML message with attributes on body tag',
                    '33 - HTML message with unwanted tags inside body tag',
                    '34 - Message with no MessageID header',
                    '35 - Message with some invalid headers',
                    '36 - Microsoft specific code',
                    '37 - Image using application/octet-steam content-type',
                    '38 - E-mail address too long',
                    '39 - Link in content',
                    '40.1 - Empty content (multipart)',
                    '40.2 - Empty content (html)',
                    '40.3 - Empty content (plain text)',
                    '41 - Image src without quotes',
                    '42 - Missing Content Type',
                    '43 - Korean encoding issue',
                    '44 - Hebrew encoding issue',
                    '47 - Missing charset parameter',
                    '49 - Message with invalid CC email address',
                    '53 - Large HTML Email Test',
                    '54 - Invalid charset',
                    '55 - Invalid UTF-8 body',
                    $long_subject_expected,
                ],
            ],
            // Mails having "normal" user as observer
            [
                'users_id'      => $nuid,
                'actor_type'    => \CommonITILActor::OBSERVER,
                'tickets_names' => [
                    'Ticket with observer',     // add_cc_to_observer = true
                    'Ticket with multiple to',  // add_to_to_observer = true
                    '_ticket101',               // add_cc_to_observer = true on followup
                ],
            ],
        ];

        // Tickets on which content should be checked (key is ticket name)
        $tickets_contents = [
            // Plain text on mono-part email
            'PHP fatal error' => <<<PLAINTEXT
On some cases, doing the following:
# blahblah

Will cause a PHP fatal error:
# blahblah

Best regards,
PLAINTEXT,
            // Email without charset parameter (47-missing-charset.eml) - tests ISO-8859-1 to UTF-8 fallback
            '47 - Missing charset parameter' => 'ATTENTION: Ne cliquez pas sur les liens ou n\'ouvrez pas les pièces jointes si vous n\'êtes pas sûr du contenu.',
            // HTML on multi-part email
            'Re: [GLPI #0038927] Update - Issues with new Windows 10 machine' => <<<HTML
<p>This message have reply to header, requester should be get from this header.</p>
HTML,
            'Mono-part HTML message' => <<<HTML
<p>This HTML message does not use <strong>"multipart/alternative"</strong> format.</p>
HTML,
            '26 Illegal char in body' => <<<PLAINTEXT
这是很坏的Minus C Blabla
PLAINTEXT,
            '28 Multiple attachments no extension' => <<<HTML
<div>&nbsp;</div><div>Test</div><div>&nbsp;</div>
HTML,
            '31 - HTML message without body' => <<<HTML
This HTML message does not have a <i>body</i> tag.
HTML,
            '32 - HTML message with attributes on body tag' => <<<HTML
This HTML message has an attribut on its <i>body</i> tag.
HTML,
            '33 - HTML message with unwanted tags inside body tag' => <<<HTML
<p>This HTML message constains style, scripts and meta tags.</p>
    
    <p>It also contains text,</p>
    
    <p>between</p>
    
    <p>these unwanted</p>
    
    <p>tags.</p>
HTML,
            '35 - Message with some invalid headers' => <<<PLAINTEXT
This message has some invalid headers, but it should collected anyways.
PLAINTEXT,
            '36 - Microsoft specific code' => <<<HTML
<div class=WordSection1>
      <p class=MsoNormal>
        <span style='font-family:Roboto'>First Line</span>
      </p>
      <p class=MsoNormal>
        <span style='font-family:Roboto'></span>
      </p>
      <p class=MsoListParagraph style='text-indent:-18.0pt;mso-list:l0 level1 lfo1'>
        <span style='font-family:Roboto'><span style='mso-list:Ignore'>-<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; </span></span></span>
        <span style='font-family:Roboto'>First hyphen</span>
      </p>
      <p class=MsoListParagraph style='text-indent:-18.0pt;mso-list:l0 level1 lfo1'>
        <span style='font-family:Roboto'><span style='mso-list:Ignore'>-<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; </span></span></span>
        <span style='font-family:Roboto'>Second hyphen</span>
      </p>
      <p class=MsoListParagraph style='text-indent:-18.0pt;mso-list:l0 level1 lfo1'>
        <span style='font-family:Roboto'><span style='mso-list:Ignore'>-<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; </span></span></span>
        <span style='font-family:Roboto'>Third hyphen</span>
      </p>
      <p class=MsoListParagraph style='margin-left:72.0pt;text-indent:-18.0pt;mso-list:l0 level2 lfo1'>
        <span style='font-family:"Courier New"'><span style='mso-list:Ignore'>o<span style='font:7.0pt "Times New Roman"'>&nbsp;&nbsp; </span></span></span>
        <span style='font-family:Roboto'>Next tab hyphen</span>
      </p>
      <p class=MsoListParagraph style='margin-left:108.0pt;text-indent:-18.0pt;mso-list:l0 level3 lfo1'>
        <span style='font-family:Wingdings'><span style='mso-list:Ignore'>▪<span style='font:7.0pt "Times New Roman"'>&nbsp; </span></span></span>
        <span style='font-family:Roboto'>Next next tab hypen</span>
      </p>
      <p class=MsoNormal>
        <span style='font-family:Roboto'></span>
      </p>
      
    </div>
HTML,
            '39 - Link in content' => <<<PLAINTEXT
This HTML message has a link  <https://glpi-project.org>.
PLAINTEXT,
            '40.1 - Empty content (multipart)' => '',
            '40.2 - Empty content (html)' => '',
            '40.3 - Empty content (plain text)' => '',
            '42 - Missing Content Type' => <<<PLAINTEXT
Notifications in this message: 3
================================

15:23:03 UPS Notification from rtr.XXXX - Tue, 28 Nov 2023 15:23:03 +0100

Communications with UPS SC1500I lost
15:23:08 UPS Notification from rtr.XXXX - Tue, 28 Nov 2023 15:23:08 +0100

UPS SC1500I is unavailable
15:23:13 UPS Notification from rtr.XXXX - Tue, 28 Nov 2023 15:23:13 +0100

Communications with UPS SC1500I established
PLAINTEXT,
            '43 - Korean encoding issue' => <<<PLAINTEXT
<div class="elementToProof" style="text-align: left; text-indent: 0px; background-color: rgb(255, 255, 255); margin: 0px; font-family: Aptos, Aptos_EmbeddedFont, Aptos_MSFontService, Calibri, Helvetica, sans-serif; font-size: 12pt; color: rgb(0, 0, 0);">
다리는 계절입니다. 따뜻한 날씨와 함께 바다에서 수영하거나 산으로 여행을 떠날 수 있습니다. 또한 친구들과 바비큐 파티를</div>
<div style="text-align: left; text-indent: 0px; background-color: rgb(255, 255, 255); margin: 0px; font-family: Aptos, Aptos_EmbeddedFont, Aptos_MSFontService, Calibri, Helvetica, sans-serif; font-size: 12pt; color: rgb(0, 0, 0);">
뜻한 날씨와&nbsp;</div>
<div style="margin: 0px; font-family: Aptos, Aptos_EmbeddedFont, Aptos_MSFontService, Calibri, Helvetica, sans-serif; font-size: 12pt; color: rgb(0, 0, 0);">
<br>
</div>
<div class="elementToProof" style="font-family: Aptos, Aptos_EmbeddedFont, Aptos_MSFontService, Calibri, Helvetica, sans-serif; font-size: 12pt; color: rgb(0, 0, 0);">
<br>
</div>
PLAINTEXT,
            '44 - Hebrew encoding issue' => <<<PLAINTEXT
<div class="WordSection1">
<p class="MsoNormal"><span lang="EN-US">Testing at the request of glpi support</span></p>
<p class="MsoNormal" dir="RTL" style="text-align:right;direction:rtl;unicode-bidi:embed">
<span lang="HE" style="font-family:&quot;Arial&quot;,sans-serif">בדיקה של מייל עם עברית ואנגלית</span></p>
</div>
PLAINTEXT,
            // Email declaring an invalid charset (54-invalid-charset.eml).
            // The declared charset is not a charset name at all, contents encoding has to be detected.
            '54 - Invalid charset' => <<<HTML
<p>This message declares an invalid charset: café and pièces jointes.</p>
HTML,
            // Email declaring the UTF-8 charset but containing invalid UTF-8 sequences
            // (55-invalid-utf8-body.eml).
            // Contents encoding has to be detected, otherwise the ticket creation would fail on
            // DB servers that reject invalid UTF-8 sequences, and the message would stay in the
            // mailbox, blocking the whole mailgate crontask on every run.
            // See https://github.com/glpi-project/glpi/issues/25325
            '55 - Invalid UTF-8 body' => <<<HTML
<p>This message declares the UTF-8 charset but contains invalid bytes: café and pièces jointes.</p>
HTML,
        ];

        foreach ($actors_specs as $actor_specs) {
            $iterator = $DB->request([
                'SELECT' => ['t.id', 't.name', 't.content', 'tu.users_id'],
                'FROM'   => Ticket::getTable() . " AS t",
                'INNER JOIN'   => [
                    \Ticket_User::getTable() . " AS tu"  => [
                        'ON'  => [
                            't'   => 'id',
                            'tu'  => 'tickets_id',
                        ],
                    ],
                ],
                'WHERE'  => [
                    'tu.users_id'  => $actor_specs['users_id'],
                    'tu.type'      => $actor_specs['actor_type'],
                ],
            ]);

            $names = [];
            foreach ($iterator as $data) {
                $name = $data['name'];

                if (array_key_exists($name, $tickets_contents)) {
                    $this->assertEquals($tickets_contents[$name], $data['content']);
                }

                $this->assertStringNotContainsString('cid:', $data['content']); // check that images were correctly imported

                $names[] = $name;
            }

            sort($names);
            sort($actor_specs['tickets_names']);
            $this->assertSame($actor_specs['tickets_names'], $names);
            $this->assertCount(count($actor_specs['tickets_names']), $iterator);
        }

        // Check creation of expected documents
        $expected_docs = [
            '00-logoteclib.png' => 'image/png',
            '01-screenshot-2018-4-12-observatoire-france-tres-haut-debit.png' => 'image/png',
            '01-test.JPG' => 'image/jpeg',
            '15-image001.png' => 'image/png',
            '18-blank.gif' => 'image/gif',
            '19-secl-chas.gif' => 'image/gif',
            '20-special-chars.gif' => 'image/gif',
            '24.1-zhang-wen-jian-ming-jiang-dao-zhi-nei-rong-chu-zhi-biao-tou-zhong-de-lian-xu-xing.txt' => 'text/plain',
            '24.2-zhong-guo-zi-fu.txt' => 'text/plain',
            '25-new-text-document.txt' => 'text/plain',
            '1234567890' => 'text/plain',
            '1234567890_2' => 'text/plain',
            '1234567890_3' => 'text/plain',
            '37-red-dot.png' => 'image/png',
            '41-blue-dot.png' => 'image/png',
        ];

        $iterator = $DB->request(
            [
                'SELECT' => ['d.filename', 'd.mime'],
                'FROM'   => \Document::getTable() . " AS d",
                'INNER JOIN'   => [
                    \Document_Item::getTable() . " AS d_item"  => [
                        'ON'  => [
                            'd'      => 'id',
                            'd_item' => 'documents_id',
                            [
                                'AND' => [
                                    'd_item.itemtype'      => 'Ticket',
                                    'd_item.date_creation' => $_SESSION["glpi_currenttime"],
                                ],
                            ],
                        ],
                    ],
                ],
            ]
        );

        $filenames = [];
        foreach ($iterator as $data) {
            $filenames[$data['filename']] = $data['mime'];
        }
        ksort($filenames);
        ksort($expected_docs);
        $this->assertSame($expected_docs, $filenames);

        $this->assertCount(count($expected_docs), $iterator);

        // Check creation of expected followups
        $expected_followups = [
            [
                'items_id' => 100,
                'users_id' => $tuid,
                'content'  => 'This is a reply that references Ticket 100 in In-Reply-To header (old format).' . "\r\n" . 'It should be added as followup.',
            ],
            [
                'items_id' => 100,
                'users_id' => $tuid,
                'content'  => 'This is a reply that references Ticket 100 in References header (old format).' . "\r\n" . 'It should be added as followup.',
            ],
            [
                'items_id' => 101,
                'users_id' => $tuid,
                'content'  => 'This is a reply that references Ticket 101 in its subject.' . "\r\n" . 'It should be added as followup.',
            ],
            [
                'items_id' => 100,
                'users_id' => $tuid,
                'content'  => 'This is a reply that references Ticket 100 in In-Reply-To header (new format).' . "\r\n" . 'It should be added as followup.',
            ],
            [
                'items_id' => 100,
                'users_id' => $tuid,
                'content'  => 'This is a reply that references Ticket 100 in References header (new format).' . "\r\n" . 'It should be added as followup.',
            ],
            [
                'items_id' => 101,
                'users_id' => $tuid,
                'content'  => 'This is a reply that references Ticket 101 with users in Cc header.' . "\r\n" . 'Cc users that are not yet actors of the ticket should be added as observers.',
            ],
            [
                'items_id' => 100,
                'users_id' => $tuid,
                'content'  => '<p dir="ltr">Reply from Proton Android client</p>' . "\n"
                    . '<p dir="ltr">Sent from Proton Mail for Android</p>' . "\n"
                    . '<div class="protonmail_quote"><br><br>-------- Original message --------<br> 08/09/2025 16:42, TECH <tech@glpi-project.org> has written :<br><blockquote class="protonmail_quote">' . "\r\n"
                    . '<br><br>' . "\n"
                    . '</blockquote></div>',
            ],
            [
                // 29.1-ticket-followup-above-header-and-under-footer-lines.eml
                'items_id' => 101,
                'users_id' => $tuid,
                'content'  => 'My followup starts above header line...' . "\r\n" . '...and finishes under footer line.',
            ],
            [
                // 29.2-ticket-followup-above-header-line.eml
                'items_id' => 101,
                'users_id' => $tuid,
                'content'  => 'My followup is located above header line.',
            ],
            [
                // 29.3-ticket-followup-under-footer-line.eml
                'items_id' => 101,
                'users_id' => $tuid,
                'content'  => 'My followup is located under footer line.',
            ],
            [
                // 29.4-ticket-followup-above-header-line-without-footer-line.eml
                'items_id' => 101,
                'users_id' => $tuid,
                'content'  => 'My followup is located above header line, and there is no footer line.',
            ],
            [
                // 29.5-ticket-followup-under-footer-line-without-header-line.eml
                'items_id' => 101,
                'users_id' => $tuid,
                'content'  => 'My followup is located under footer line, and there is no header line.',
            ],
            [
                // 29.6-ticket-followup-under-header-line-without-footer-line.eml
                'items_id' => 101,
                'users_id' => $tuid,
                'content'  => 'My followup starts under header line...' . "\r\n\r\n"
                    . 'HERE IS THE INITIAL NOTIFICATION CONTENT' . "\r\n\r\n"
                    . '...and there is no footer line.',
            ],
            [
                // 29.7-ticket-followup-under-header-line-without-footer-line.eml
                'items_id' => 101,
                'users_id' => $tuid,
                'content'  => 'My followup starts above footer line...' . "\r\n\r\n"
                    . 'HERE IS THE INITIAL NOTIFICATION CONTENT' . "\r\n\r\n"
                    . '...and there is no header line.',
            ],
            [
                // 51-supplier-reply.eml - Supplier reply to ticket 100
                'items_id' => 100,
                'users_id' => 0,
                'content'  => 'From supplier@glpi-project.org' . "\r\n\r\n"
                    . 'This is a reply from the assigned supplier.' . "\r\n"
                    . 'The supplier should be able to add a followup to this ticket.',
            ],
        ];

        foreach ($expected_followups as $expected_followup) {
            $this->assertEquals(
                1,
                countElementsInTable(ITILFollowup::getTable(), $expected_followup),
                sprintf("Followup not found:\n> %s", $expected_followup['content'])
            );
        }

        // Cc users of a followup are added once as observers, existing actors are kept as is
        $ticket_101_actors = [];
        foreach ($DB->request(['FROM' => \Ticket_User::getTable(), 'WHERE' => ['tickets_id' => 101]]) as $data) {
            $ticket_101_actors[] = [$data['users_id'], $data['type']];
        }
        sort($ticket_101_actors);
        $expected_actors = [
            [$nuid, \CommonITILActor::OBSERVER],
            [$post_only_id, \CommonITILActor::OBSERVER],
            [$test_user_id, \CommonITILActor::REQUESTER],
        ];
        sort($expected_actors);
        $this->assertSame($expected_actors, $ticket_101_actors);
    }

    public function testAddItemFromMessageCatchesInsertFailure(): void
    {
        $collector = new \MailCollector();

        $item = new class extends \CommonDBTM {
            public function add(array $input, $options = [], $history = true)
            {
                throw new \RuntimeException('Simulated DB insert failure');
            }
        };

        $result = $this->callPrivateMethod($collector, 'addItemFromMessage', $item, []);

        $this->assertFalse($result);
        $this->hasPhpLogRecordThatContains('Simulated DB insert failure', LogLevel::ERROR);
    }

    public static function anonymousCcObserversProvider(): iterable
    {
        yield 'anonymous requester of the ticket' => [
            'sender'             => 'requester@example.com',
            'expected_observers' => ['already-observer@example.com', 'new-observer@example.com'],
        ];
        yield 'anonymous sender not actor of the ticket' => [
            'sender'             => 'stranger@example.com',
            'expected_observers' => ['already-observer@example.com'],
        ];
    }

    #[DataProvider('anonymousCcObserversProvider')]
    public function testAddAnonymousCcObserversToExistingTicket(string $sender, array $expected_observers): void
    {
        global $CFG_GLPI, $DB;

        $CFG_GLPI['use_anonymous_helpdesk'] = 1;

        $collector = $this->createItem(\MailCollector::class, [
            'name'               => 'collector@glpi-project.org',
            'mail_server'        => 'dovecot',
            'server_type'        => '/imap',
            'add_cc_to_observer' => 1,
        ], ['mail_server', 'server_type']);
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket answered with anonymous users in Cc',
            'content'     => 'Content',
            'entities_id' => 0,
        ]);
        $this->createItem(\Ticket_User::class, [
            'tickets_id'        => $ticket->getID(),
            'users_id'          => 0,
            'type'              => \CommonITILActor::OBSERVER,
            'alternative_email' => 'already-observer@example.com',
        ]);
        $this->createItem(\Ticket_User::class, [
            'tickets_id'        => $ticket->getID(),
            'users_id'          => 0,
            'type'              => \CommonITILActor::REQUESTER,
            'alternative_email' => 'requester@example.com',
        ]);

        $message = $this->buildMessage([
            'From'       => $sender,
            'To'         => 'collector@glpi-project.org',
            'Cc'         => 'new-observer@example.com, already-observer@example.com',
            'Subject'    => 'Re: Ticket answered with anonymous users in Cc',
            'Date'       => date('r'),
            'Message-ID' => '<anonymous-cc-test@glpi-project.org>',
        ]);
        $tkt = $collector->buildTicket(1, $message, ['mailgates_id' => $collector->getID()]);

        $this->callPrivateMethod($collector, 'addObserversToExistingTicket', $ticket, $tkt);

        $observers = [];
        $iterator = $DB->request([
            'FROM'  => \Ticket_User::getTable(),
            'WHERE' => ['tickets_id' => $ticket->getID(), 'type' => \CommonITILActor::OBSERVER],
            'ORDER' => 'alternative_email',
        ]);
        foreach ($iterator as $data) {
            $observers[] = [$data['users_id'], $data['alternative_email']];
        }
        $this->assertSame(
            array_map(static fn(string $email): array => [0, $email], $expected_observers),
            $observers
        );
    }

    public function testAddObserversToExistingTicketRaisesObserverEventOnce(): void
    {
        global $CFG_GLPI, $DB;

        $CFG_GLPI['use_anonymous_helpdesk'] = 1;
        $CFG_GLPI['use_notifications']      = 1;
        $CFG_GLPI['notifications_mailing']  = 1;

        $collector = $this->createItem(\MailCollector::class, [
            'name'               => 'collector@glpi-project.org',
            'mail_server'        => 'dovecot',
            'server_type'        => '/imap',
            'add_cc_to_observer' => 1,
        ], ['mail_server', 'server_type']);
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket answered with several new users in Cc',
            'content'     => 'Content',
            'entities_id' => 0,
        ]);
        $this->createItem(\Ticket_User::class, [
            'tickets_id'        => $ticket->getID(),
            'users_id'          => 0,
            'type'              => \CommonITILActor::REQUESTER,
            'alternative_email' => 'requester@example.com',
        ]);

        $message = $this->buildMessage([
            'From'       => 'requester@example.com',
            'To'         => 'collector@glpi-project.org',
            'Cc'         => 'first-observer@example.com, second-observer@example.com',
            'Subject'    => 'Re: Ticket answered with several new users in Cc',
            'Date'       => date('r'),
            'Message-ID' => '<observer-event-once-test@glpi-project.org>',
        ]);
        $tkt = $collector->buildTicket(1, $message, ['mailgates_id' => $collector->getID()]);

        $this->callPrivateMethod($collector, 'addObserversToExistingTicket', $ticket, $tkt);

        $recipients = array_column(iterator_to_array($DB->request([
            'SELECT' => 'recipient',
            'FROM'   => \QueuedNotification::getTable(),
            'WHERE'  => ['itemtype' => Ticket::class, 'items_id' => $ticket->getID(), 'event' => 'observer_user'],
            'ORDER'  => 'recipient',
        ]), false), 'recipient');
        $this->assertSame(['admsys@localhost', 'first-observer@example.com', 'second-observer@example.com'], $recipients);
    }

    public function testAddObserversToExistingTicketCatchesInsertFailure(): void
    {
        global $CFG_GLPI, $DB, $PLUGIN_HOOKS;

        $CFG_GLPI['use_anonymous_helpdesk'] = 1;

        $collector = $this->createItem(\MailCollector::class, [
            'name'               => 'collector@glpi-project.org',
            'mail_server'        => 'dovecot',
            'server_type'        => '/imap',
            'add_cc_to_observer' => 1,
        ], ['mail_server', 'server_type']);
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket answered with a failing observer insert',
            'content'     => 'Content',
            'entities_id' => 0,
        ]);
        $this->createItem(\Ticket_User::class, [
            'tickets_id'        => $ticket->getID(),
            'users_id'          => 0,
            'type'              => \CommonITILActor::REQUESTER,
            'alternative_email' => 'requester@example.com',
        ]);

        $message = $this->buildMessage([
            'From'       => 'requester@example.com',
            'To'         => 'collector@glpi-project.org',
            'Cc'         => 'failing-observer@example.com, new-observer@example.com',
            'Subject'    => 'Re: Ticket answered with a failing observer insert',
            'Date'       => date('r'),
            'Message-ID' => '<failing-observer-test@glpi-project.org>',
        ]);
        $tkt = $collector->buildTicket(1, $message, ['mailgates_id' => $collector->getID()]);

        $hooks_backup = $PLUGIN_HOOKS;
        $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['tester'][\Ticket_User::class] = static function (\Ticket_User $item): void {
            if ($item->input['alternative_email'] === 'failing-observer@example.com') {
                throw new \RuntimeException('Simulated observer insert failure');
            }
        };
        try {
            $this->callPrivateMethod($collector, 'addObserversToExistingTicket', $ticket, $tkt);
        } finally {
            $PLUGIN_HOOKS = $hooks_backup;
        }

        $this->hasPhpLogRecordThatContains('Simulated observer insert failure', LogLevel::ERROR);
        $observers = array_column(iterator_to_array($DB->request([
            'SELECT' => 'alternative_email',
            'FROM'   => \Ticket_User::getTable(),
            'WHERE'  => ['tickets_id' => $ticket->getID(), 'type' => \CommonITILActor::OBSERVER],
        ]), false), 'alternative_email');
        $this->assertSame(['new-observer@example.com'], $observers);
    }

    public static function mailServerProtocolsProvider()
    {
        return [
            [
                'cnx_string'        => '',
                'expected_type'     => '',
                'expected_protocol' => null,
                'expected_mailbox'  => null,
            ],
            [
                'cnx_string'        => '{mail.domain.org/imap}',
                'expected_type'     => 'imap',
                'expected_protocol' => ImapProtocol::class,
                'expected_mailbox'  => Mailbox::class,
            ],
            [
                'cnx_string'        => '{mail.domain.org/imap/ssl/debug}INBOX',
                'expected_type'     => 'imap',
                'expected_protocol' => ImapProtocol::class,
                'expected_mailbox'  => Mailbox::class,
            ],
            // POP protocol is not supported anymore
            [
                'cnx_string'        => '{mail.domain.org/pop}',
                'expected_type'     => '',
                'expected_protocol' => null,
                'expected_mailbox'  => null,
            ],
            [
                'cnx_string'        => '{mail.domain.org/unknown-type/ssl}',
                'expected_type'     => '',
                'expected_protocol' => null,
                'expected_mailbox'  => null,
            ],
        ];
    }

    #[DataProvider('mailServerProtocolsProvider')]
    public function testGetMailServerProtocols(
        string $cnx_string,
        string $expected_type,
        ?string $expected_protocol,
        ?string $expected_mailbox
    ) {
        $type = \Toolbox::parseMailServerConnectString($cnx_string)['type'];

        $this->assertEquals($expected_type, $type);

        if ($expected_protocol !== null) {
            $this->assertInstanceOf($expected_protocol, \Toolbox::getMailServerProtocolInstance($type));
        } else {
            $this->assertNull(\Toolbox::getMailServerProtocolInstance($type));
        }

        $config = [
            'host'     => 'dovecot',
            'username' => 'testuser',
            'password' => 'applesauce',
        ];
        if ($expected_mailbox !== null) {
            $this->assertInstanceOf($expected_mailbox, \Toolbox::getMailServerMailboxInstance($type, $config));
        } else {
            $this->assertNull(\Toolbox::getMailServerMailboxInstance($type, $config));
        }
    }


    public static function mailServerProtocolsHookProvider()
    {
        // Check that invalid hook result does not alter core protocols specs
        yield [
            'allow_plugins_protocols'   => true,
            'hook_result'               => 'invalid result',
            'type'                      => 'imap',
            'expected_warning'          => 'Invalid value returned by "mail_server_protocols" hook.',
            'expected_protocol'         => ImapProtocol::class,
            'expected_mailbox'          => Mailbox::class,
        ];

        // Check that hook cannot alter core IMAP protocol
        yield [
            'allow_plugins_protocols'   => true,
            'hook_result'               => [
                'imap' => [
                    'label'    => 'Override test',
                    'protocol' => 'SomeClass',
                    'mailbox'  => 'SomeClass',
                ],
            ],
            'type'                      => 'imap',
            'expected_warning'          => 'Protocol "imap" is already defined and cannot be overwritten.',
            'expected_protocol'         => ImapProtocol::class,
            'expected_mailbox'          => Mailbox::class,
        ];

        // Check that class must exist
        yield [
            'allow_plugins_protocols'   => true,
            'hook_result'               => [
                'custom-protocol' => [
                    'label'    => 'Invalid class',
                    'protocol' => 'SomeClass1',
                    'mailbox'  => 'SomeClass2',
                ],
            ],
            'type'                      => 'custom-protocol',
            'expected_warning'          => 'Invalid specs for protocol "custom-protocol".',
            'expected_protocol'         => null,
            'expected_mailbox'          => null,
        ];

        // Check that class must implement expected functions
        yield [
            'allow_plugins_protocols'   => true,
            'hook_result'               => [
                'custom-protocol' => [
                    'label'    => 'Invalid class',
                    'protocol' => 'Plugin',
                    'mailbox'  => 'Migration',
                ],
            ],
            'type'                      => 'custom-protocol',
            'expected_warning'          => 'Invalid specs for protocol "custom-protocol".',
            'expected_protocol'         => null,
            'expected_mailbox'          => null,
        ];

        // Check valid case using class names
        yield [
            'allow_plugins_protocols'   => true,
            'hook_result'               => [
                'custom-protocol' => [
                    'label'    => 'Custom email protocol',
                    'protocol' => \PluginTesterFakeProtocol::class,
                    'mailbox'  => \PluginTesterFakeMailbox::class,
                ],
            ],
            'type'                      => 'custom-protocol',
            'expected_warning'          => null,
            'expected_protocol'         => \PluginTesterFakeProtocol::class,
            'expected_mailbox'          => \PluginTesterFakeMailbox::class,
        ];

        // Check valid case using class names is not returned if plugins protocols are not allowed
        yield [
            'allow_plugins_protocols'   => false,
            'hook_result'               => [
                'custom-protocol' => [
                    'label'    => 'Custom email protocol',
                    'protocol' => \PluginTesterFakeProtocol::class,
                    'mailbox'  => \PluginTesterFakeMailbox::class,
                ],
            ],
            'type'                      => 'custom-protocol',
            'expected_warning'          => null,
            'expected_protocol'         => null,
            'expected_mailbox'          => null,
        ];

        // Check valid case using callback
        yield [
            'allow_plugins_protocols'   => true,
            'hook_result'               => [
                'custom-protocol' => [
                    'label'    => 'Custom email protocol',
                    'protocol' => function () {
                        return new \PluginTesterFakeProtocol();
                    },
                    'mailbox'  => function (array $config) {
                        return new \PluginTesterFakeMailbox($config);
                    },
                ],
            ],
            'type'                      => 'custom-protocol',
            'expected_warning'          => null,
            'expected_protocol'         => \PluginTesterFakeProtocol::class,
            'expected_mailbox'          => \PluginTesterFakeMailbox::class,
        ];

        // Check valid case using callback is not returned if plugins protocols are not allowed
        yield [
            'allow_plugins_protocols'   => false,
            'hook_result'               => [
                'custom-protocol' => [
                    'label'    => 'Custom email protocol',
                    'protocol' => function () {
                        return new \PluginTesterFakeProtocol();
                    },
                    'mailbox'  => function (array $config) {
                        return new \PluginTesterFakeMailbox($config);
                    },
                ],
            ],
            'type'                      => 'custom-protocol',
            'expected_warning'          => null,
            'expected_protocol'         => null,
            'expected_mailbox'          => null,
        ];
    }

    #[DataProvider('mailServerProtocolsHookProvider')]
    public function testGetAdditionnalMailServerProtocols(
        bool $allow_plugins_protocols,
        $hook_result,
        string $type,
        ?string $expected_warning,
        ?string $expected_protocol,
        ?string $expected_mailbox
    ) {
        global $PLUGIN_HOOKS;

        $hooks_backup = $PLUGIN_HOOKS;

        $PLUGIN_HOOKS['mail_server_protocols']['tester'] = function () use ($hook_result) {
            return $hook_result;
        };

        // Get protocol
        $protocol = null;
        $getProtocol = function () use ($type, $allow_plugins_protocols, &$protocol) {
            $protocol = \Toolbox::getMailServerProtocolInstance($type, $allow_plugins_protocols);
        };

        $getProtocol();
        if ($expected_warning !== null) {
            $this->hasPhpLogRecordThatContains(
                $expected_warning,
                LogLevel::WARNING
            );
        }

        // Get mailbox
        $mailbox   = null;
        $getMailbox = function () use ($type, $allow_plugins_protocols, &$mailbox) {
            $config = [
                'host'     => 'dovecot',
                'username' => 'testuser',
                'password' => 'applesauce',
            ];
            $mailbox = \Toolbox::getMailServerMailboxInstance($type, $config, $allow_plugins_protocols);
        };
        $getMailbox();
        if ($expected_warning !== null) {
            $this->hasPhpLogRecordThatContains(
                $expected_warning,
                LogLevel::WARNING
            );
        }

        $PLUGIN_HOOKS = $hooks_backup;

        if ($expected_protocol !== null) {
            $this->assertInstanceOf($expected_protocol, $protocol);
        } else {
            $this->assertNull($protocol);
        }

        if ($expected_mailbox !== null) {
            $this->assertInstanceOf($expected_mailbox, $mailbox);
        } else {
            $this->assertNull($mailbox);
        }
    }



    public static function cleanContentProvider()
    {
        return [
            [
                'filter' => '<a href="mailto:test@mail.local%3cmailto:test@mail.local">test@mail.local&lt;mailto:test@mail.local&gt;</a>',
                'mail_content' => 'Text before<a href="mailto:test@mail.local%3cmailto:test@mail.local">test@mail.local&lt;mailto:test@mail.local&gt;</a>Text after',
                'expected' => 'Text beforeText after',
            ],
            [
                'filter' => '<a href="mailto:test@mail.local%3cmailto:test@mail.local">test@mail.local&lt;mailto:test@mail.local</a>&gt;',
                'mail_content' => 'Text before<a href="mailto:test2@mail.local%3cmailto:test2@mail.local">test2@mail.local&lt;mailto:test2@mail.local&gt;</a>Text after',
                'expected' => 'Text before<a href="mailto:test2@mail.local%3cmailto:test2@mail.local">test2@mail.local&lt;mailto:test2@mail.local&gt;</a>Text after',
            ],
        ];
    }


    #[DataProvider('cleanContentProvider')]
    public function testCleanContent(
        string $filter,
        string $mail_content,
        string $expected
    ) {
        $this->createItem(
            'BlacklistedMailContent',
            [
                'name' => __METHOD__,
                'content' => $filter,
            ]
        );

        $original = $mail_content;

        $mailcollector = new \MailCollector();
        $result = $mailcollector->cleanContent($original);
        $this->assertEquals($expected, $result);
    }

    public function testBlacklistedDocumentNotImportedFromMail()
    {
        global $DB;

        // Use existing test fixture files
        $png_file = GLPI_ROOT . '/tests/fixtures/uploads/foo.png';

        // Calculate SHA1 from existing files
        $png_sha1 = sha1_file($png_file);

        // Create blacklisted documents with matching SHA1
        $doc = $this->createDocumentWithFilename(
            [
                'entities_id' => 0,
                'name' => 'Blacklisted PNG Document',
                'filename' => 'blacklisted.png',
                'is_blacklisted' => 1,
            ]
        );
        $this->assertTrue($DB->update(\Document::getTable(), ['sha1sum' => $png_sha1], ['id' => $doc->getID()]));

        // Test 1: Auto-import (mail collector) should be blocked
        \Safe\copy($png_file, GLPI_TMP_DIR . '/foo.png');

        $ticket = $this->createItem(
            Ticket::class,
            [
                'name' => 'Test ticket with blacklisted document',
                'content' => 'Test content',
                '_users_id_requester' => 2,
                'entities_id' => 0,
                '_auto_import' => 1,
                '_filename' => ['foo.png'],
            ]
        );

        // Verify no Document_Item created for blacklisted documents
        $doc_items_auto = getAllDataFromTable(\Document_Item::getTable(), [
            'itemtype' => Ticket::getType(),
            'items_id' => $ticket->getID(),
        ]);
        $this->assertCount(0, $doc_items_auto, 'No documents should be attached when auto-imported');

        // Test 2: Manual upload should work (not blocked)
        $png_file_manual = GLPI_ROOT . '/tests/fixtures/uploads/bar.png';

        \Safe\copy($png_file_manual, GLPI_TMP_DIR . '/bar.png');

        $ticket = $this->createItem(
            Ticket::class,
            [
                'name' => 'Test ticket with no blacklisted document',
                'content' => 'Test content',
                '_users_id_requester' => 2,
                'entities_id' => 0,
                '_filename' => ['bar.png'],
            ]
        );

        // Verify documents are attached when manually uploaded
        $doc_items_manual = getAllDataFromTable(\Document_Item::getTable(), [
            'itemtype' => Ticket::getType(),
            'items_id' => $ticket->getID(),
        ]);
        $this->assertCount(1, $doc_items_manual, 'Documents should be attached when manually uploaded');

        // Cleanup temporary copies only
        \Safe\unlink(GLPI_TMP_DIR . '/foo.png');
        \Safe\unlink(GLPI_TMP_DIR . '/bar.png');
    }

    public function testGetAttachedPreservesCrlfForRfc822Parts(): void
    {
        // RFC 2822 requires CRLF (\r\n) line endings in email messages.
        // If embedded emails (message/rfc822 attachments) lose their CRLF line endings,
        // Quoted-Printable soft line breaks (=\r\n becomes =\n) are broken, and the
        // extracted EML file is unreadable in strict clients such as Outlook.
        // This test verifies that GLPI preserves CRLF line endings in extracted
        // message/rfc822 attachments.

        // Register EML as a valid document type (not present by default).
        $this->createItem(\DocumentType::class, [
            'name'         => 'E-Mail',
            'ext'          => 'eml',
            'is_uploadable' => 1,
        ]);

        $crlf = "\r\n";

        // Build the embedded email (the message/rfc822 part) with CRLF line endings
        // and Quoted-Printable encoded content that contains non-ASCII characters.
        // The QP soft line break "=\r\n" must survive extraction to remain valid.
        $embedded_email = implode($crlf, [
            'From: original@example.com',
            'To: receiver@glpi-project.org',
            'Subject: Original message with special chars',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=iso-8859-1',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            'Bonjour, voici un r=E9sum=E9 avec des caract=E8res sp=E9ciaux: caf=E9.',
            '',
        ]);

        // Build the outer multipart email that wraps the embedded one.
        // The whole string uses CRLF, simulating what an IMAP server delivers.
        $raw = implode($crlf, [
            'From: sender@example.com',
            'To: receiver@glpi-project.org',
            'Message-ID: <rfc822-crlf-test@glpi-project.org>',
            'Subject: Forwarded: Original message with special chars',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="test-boundary-48"',
            '',
            '--test-boundary-48',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Please find the forwarded email below.',
            '--test-boundary-48',
            'Content-Type: message/rfc822',
            'Content-Disposition: attachment',
            '',
            $embedded_email,
            '--test-boundary-48--',
            '',
        ]);

        $message = \MailCollector::parseMessage($raw);

        $tmp_path = GLPI_TMP_DIR . '/test_rfc822_crlf_' . uniqid();
        mkdir($tmp_path);

        $collector = new \MailCollector();
        $files = $collector->getAttached($message, $tmp_path . '/', PHP_INT_MAX);

        $this->assertCount(1, $files, 'Should have extracted exactly one message/rfc822 attachment');

        $filename = array_key_first($files);
        $extracted_content = file_get_contents($tmp_path . '/' . $filename);

        // Clean up temporary files
        unlink($tmp_path . '/' . $filename);
        rmdir($tmp_path);

        // The extracted EML file must use CRLF line endings (RFC 2822 requirement).
        $this->assertStringContainsString(
            "\r\n",
            $extracted_content,
            'Extracted EML attachment must use CRLF line endings as required by RFC 2822'
        );
    }

    public function testGetAttachedNamesUnnamedPartsFromTheirPosition(): void
    {
        $image = chunk_split(base64_encode(file_get_contents(GLPI_ROOT . '/tests/fixtures/uploads/foo.png')), 76, "\r\n");

        $raw = implode("\r\n", [
            'From: sender@example.com',
            'To: receiver@glpi-project.org',
            'Message-ID: <unnamed-parts-test@glpi-project.org>',
            'Subject: Unnamed parts',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="test-boundary"',
            '',
            '--test-boundary',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Message contents...',
            '--test-boundary',
            'Content-Type: image/png',
            'Content-Transfer-Encoding: base64',
            '',
            $image,
            '--test-boundary',
            'Content-Type: image/png',
            'Content-Transfer-Encoding: base64',
            '',
            $image,
            '--test-boundary--',
            '',
        ]);

        $tmp_path = GLPI_TMP_DIR . '/test_unnamed_parts_' . uniqid();
        mkdir($tmp_path);

        $collector = new \MailCollector();
        $files = $collector->getAttached(\MailCollector::parseMessage($raw), $tmp_path . '/', PHP_INT_MAX);

        foreach ($files as $filename) {
            unlink($tmp_path . '/' . $filename);
        }
        rmdir($tmp_path);

        // Generated names are based on the part position (the text part being the first one).
        $this->assertSame(['doc_2.png', 'doc_3.png'], array_values($files));
    }

    public function testGetAttachedFallbacksOnContentTypeNameWhenFilenameIsEmpty(): void
    {
        $raw = implode("\r\n", [
            'From: sender@example.com',
            'To: receiver@glpi-project.org',
            'Message-ID: <empty-filename-test@glpi-project.org>',
            'Subject: Empty filename',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="test-boundary"',
            '',
            '--test-boundary',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Message contents...',
            '--test-boundary',
            'Content-Type: text/plain; charset=utf-8; name="report.txt"',
            'Content-Disposition: attachment; filename=""',
            '',
            'Attachment contents...',
            '--test-boundary--',
            '',
        ]);

        $tmp_path = GLPI_TMP_DIR . '/test_empty_filename_' . uniqid();
        mkdir($tmp_path);

        $collector = new \MailCollector();
        $files = $collector->getAttached(\MailCollector::parseMessage($raw), $tmp_path . '/', PHP_INT_MAX);

        foreach ($files as $filename) {
            unlink($tmp_path . '/' . $filename);
        }
        rmdir($tmp_path);

        $this->assertSame(['report.txt'], array_values($files));
    }

    /**
     * See https://github.com/glpi-project/glpi/issues/20892
     * The "To" header value used for rule criteria matching must contain every
     * recipient, not just the first one, otherwise a "contains" criterion fails
     * to match when the targeted address is not listed first.
     */
    public function testGetHeadersToContainsAllRecipients()
    {
        $raw = implode("\r\n", [
            'From: sender@example.com',
            'To: First Recipient <first@glpi-project.org>, Second Recipient <second@glpi-project.org>',
            'Subject: Multiple recipients',
            'Date: ' . date('r'),
            'Message-ID: <multi-to-test@glpi-project.org>',
            '',
            'Body',
            '',
        ]);

        $message = \MailCollector::parseMessage($raw);
        $collector = new \MailCollector();
        $headers = $collector->getHeaders($message);

        $this->assertStringContainsString('first@glpi-project.org', $headers['to']);
        $this->assertStringContainsString('second@glpi-project.org', $headers['to']);
        $this->assertSame(
            ['first@glpi-project.org', 'second@glpi-project.org'],
            $headers['tos']
        );
    }

    public function testGetHeadersKeepsInvalidAddresses(): void
    {
        $raw = implode("\r\n", [
            'From: sender@example.com',
            'To: Valid Recipient <valid@glpi-project.org>, Invalid Recipient <invalid@glpi-project@org>, undisclosed-recipients:;',
            'Cc: not-an-email',
            'Subject: Invalid recipients',
            'Date: ' . date('r'),
            'Message-ID: <invalid-addresses-test@glpi-project.org>',
            '',
            'Body',
            '',
        ]);

        $collector = new \MailCollector();
        $headers = $collector->getHeaders(\MailCollector::parseMessage($raw));

        // Invalid addresses are kept, only empty ones are ignored.
        $this->assertSame(['valid@glpi-project.org', 'invalid@glpi-project@org'], $headers['tos']);
        $this->assertSame(['not-an-email'], $headers['ccs']);
    }

    public static function decodedContentProvider(): iterable
    {
        // Charset handled by mbstring.
        yield 'mbstring charset' => [
            'charset'  => 'iso-8859-1',
            'contents' => "Caf\xE9",
            'expected' => 'Café',
        ];

        // Charset only handled by iconv.
        yield 'iconv charset' => [
            'charset'  => 'iso-8859-8-i',
            'contents' => "\xE1\xE3\xE9\xF7\xE4",
            'expected' => 'בדיקה',
        ];

        // Charset that is not a valid charset name at all, contents encoding has to be detected.
        // See https://github.com/glpi-project/glpi/issues/25190
        yield 'invalid charset with ISO-8859-1 contents' => [
            'charset'  => 'text/html',
            'contents' => "Caf\xE9",
            'expected' => 'Café',
        ];
        yield 'invalid charset with UTF-8 contents' => [
            'charset'  => 'text/html',
            'contents' => 'Café',
            'expected' => 'Café',
        ];

        // Charset declared as UTF-8, but contents are not encoded in UTF-8.
        // Invalid sequences would be rejected by the DB server, contents encoding has to be detected.
        // See https://github.com/glpi-project/glpi/issues/25325
        yield 'UTF-8 charset with invalid UTF-8 contents' => [
            'charset'  => 'utf-8',
            'contents' => "Caf\xE9",
            'expected' => 'Café',
        ];
    }

    #[DataProvider('decodedContentProvider')]
    public function testGetDecodedContent(string $charset, string $contents, string $expected): void
    {
        $raw = implode("\r\n", [
            'From: sender@example.com',
            'To: receiver@glpi-project.org',
            'Subject: Charset handling',
            'MIME-Version: 1.0',
            sprintf('Content-Type: text/plain; charset="%s"', $charset),
            'Content-Transfer-Encoding: 8bit',
            '',
            $contents,
            '',
        ]);

        $collector = new \MailCollector();

        $this->assertSame($expected, trim($collector->getDecodedContent(\MailCollector::parseMessage($raw))));
    }

    public function testFetchMessageMarksMessageAsReadOnceParsed(): void
    {
        $folder = $this->fillImapFolder('fetch-message-tests', [
            $this->buildRawMessage('<fetch-message-test@glpi-project.org>', 'Message to fetch'),
        ]);
        $uid = $folder->messages()->get()->first()->uid();
        $this->assertFalse($folder->messages()->withFlags()->find($uid)->isSeen());

        $collector = $this->createImapCollector('fetch-message-tests');
        $collector->connect();

        $message = $this->callPrivateMethod($collector, 'fetchMessage', $uid);

        $this->assertSame('Message to fetch', $message->getSubject());
        $this->assertTrue($folder->messages()->withFlags()->find($uid)->isSeen());
    }

    public function testImportRefusedEmailOnlyFetchesSelectedEmail(): void
    {
        $this->login();

        $refused_folder = $this->fillImapFolder('refused-import-tests', [
            $this->buildRawMessage('<refused-1@glpi-project.org>', 'Refused email 1'),
            $this->buildRawMessage('<refused-2@glpi-project.org>', 'Refused email 2'),
            $this->buildRawMessage('<refused-3@glpi-project.org>', 'Refused email 3'),
        ]);
        $accepted_folder = $this->fillImapFolder('accepted-import-tests', []);

        $collector = $this->createImapCollector('refused-import-tests', [
            'refused'  => 'refused-import-tests',
            'accepted' => 'accepted-import-tests',
        ]);

        $users_id = getItemByTypeName('User', 'normal', true);
        $not_imported_email = $this->createItem(\NotImportedEmail::class, [
            'mailcollectors_id' => $collector->getID(),
            'from'              => 'normal@glpi-project.org',
            'to'                => 'unittests@glpi-project.org',
            'messageid'         => '<refused-2@glpi-project.org>',
            'date'              => $_SESSION['glpi_currenttime'],
            'subject'           => 'Refused email 2',
            'reason'            => \NotImportedEmail::USER_UNKNOWN,
            'users_id'          => $users_id,
        ]);

        $collector->deleteOrImportSeveralEmails([$not_imported_email->getID()], 1, 0);

        // Selected email has been imported, then moved to the accepted folder.
        $this->assertSame(1, countElementsInTable(Ticket::getTable(), ['name' => 'Refused email 2']));
        $this->assertFalse(\NotImportedEmail::getById($not_imported_email->getID()));
        $this->assertSame(
            ['Refused email 2'],
            $accepted_folder->messages()->withHeaders()->get()->map(static fn($message) => $message->subject())->values()->all()
        );

        // Other emails have not been retrieved, they are still unread.
        $remaining = $refused_folder->messages()->withHeaders()->withFlags()->get();
        $this->assertEqualsCanonicalizing(
            ['Refused email 1', 'Refused email 3'],
            $remaining->map(static fn($message) => $message->subject())->values()->all()
        );
        foreach ($remaining as $message) {
            $this->assertFalse($message->isSeen());
        }
    }

    /**
     * Empty the given IMAP folder of the test server (it is created if needed), then push the given raw messages into it.
     *
     * @param string[] $raw_messages
     */
    private function fillImapFolder(string $folder_name, array $raw_messages): FolderInterface
    {
        $mailbox = new Mailbox([
            'host'       => 'dovecot',
            'port'       => 143,
            'username'   => 'testuser',
            'password'   => 'applesauce',
            'encryption' => null,
        ]);
        $mailbox->connect();

        $mailbox->folders()->find($folder_name)?->delete();
        $folder = $mailbox->folders()->create($folder_name);

        foreach ($raw_messages as $raw_message) {
            $folder->messages()->append($raw_message);
        }

        return $folder;
    }

    /**
     * Create a mail collector on the given IMAP folder of the test server.
     *
     * @param array<string, mixed> $input
     */
    private function createImapCollector(string $folder_name, array $input = []): \MailCollector
    {
        $collector = new \MailCollector();
        $collector_id = (int) $collector->add($input + [
            'name'                => $folder_name,
            'login'               => 'testuser',
            'passwd'              => 'applesauce',
            'is_active'           => 1,
            'mail_server'         => 'dovecot',
            'server_type'         => '/imap',
            'server_port'         => 143,
            'server_ssl'          => '',
            'server_cert'         => '/novalidate-cert',
            'server_mailbox'      => $folder_name,
            'collect_only_unread' => 1,
        ]);
        $this->assertGreaterThan(0, $collector_id);
        $this->assertTrue($collector->getFromDB($collector_id));

        return $collector;
    }

    private function buildRawMessage(string $message_id, string $subject): string
    {
        return implode("\r\n", [
            'From: normal@glpi-project.org',
            'To: unittests@glpi-project.org',
            'Subject: ' . $subject,
            'Date: ' . date(DATE_RFC2822),
            'Message-ID: ' . $message_id,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=utf-8',
            'Content-Transfer-Encoding: 7bit',
            '',
            'Message contents...',
            '',
        ]);
    }
}
