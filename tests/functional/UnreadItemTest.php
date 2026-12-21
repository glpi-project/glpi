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
use ChangeTask;
use CommonDBTM;
use CommonGLPI;
use CommonITILActor;
use CommonITILObject;
use CommonITILTask;
use CommonITILValidation;
use Computer;
use CronTask;
use DB;
use DBmysql;
use Document;
use Document_Item;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Controller\UnreadItem\BellController;
use Glpi\DBAL\QueryExpression;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\HttpException;
use Glpi\Tests\DbTestCase;
use Group;
use Group_User;
use Html;
use ITILFollowup;
use ITILSolution;
use PHPUnit\Framework\Attributes\DataProvider;
use Planning;
use Problem;
use ProblemTask;
use Profile;
use ProfileRight;
use ReflectionClass;
use ReflectionMethod;
use Search;
use Session;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Ticket;
use TicketTask;
use TicketValidation;
use UnreadItem;
use User;

use function Safe\date;
use function Safe\json_decode;
use function Safe\strtotime;

class UnreadItemTest extends DbTestCase
{
    private const ALL_ACTOR_TYPES = [
        CommonITILActor::REQUESTER,
        CommonITILActor::ASSIGN,
        CommonITILActor::OBSERVER,
    ];

    /**
     * @return iterable<string, array{bool, int, bool}>
     */
    public static function cleanOldItemsProvider(): iterable
    {
        yield 'read, 2 months old' => [true, 2, false];
        yield 'read, recent' => [true, 0, true];
        yield 'unread, 4 months old' => [false, 4, false];
        yield 'unread, 2 months old' => [false, 2, true];
    }

    #[DataProvider('cleanOldItemsProvider')]
    public function testCronCleanOldItems(bool $is_read, int $months_ago, bool $is_kept): void
    {
        $this->login();

        [$ticket, $followup] = $this->createTicketWithFollowup();
        $message_id = $this->createMessage(
            users_id: getItemByTypeName(User::class, 'post-only', true),
            parent: $ticket,
            itemtype: ITILFollowup::class,
            items_id: $followup->getID(),
            is_read: $is_read,
            months_ago: $months_ago,
        );

        $task = new CronTask();
        $this->assertSame(1, UnreadItem::cronCleanOldItems($task));
        $this->assertSame($is_kept, (new UnreadItem())->getFromDB($message_id));
    }

    public function testCronCleanOldItemsCountsAllDeletedItems(): void
    {
        $this->login();

        [$ticket, $followup] = $this->createTicketWithFollowup();
        $users_id = getItemByTypeName(User::class, 'post-only', true);
        // One message deleted by each of the two queries
        $this->createMessage($users_id, $ticket, ITILFollowup::class, $followup->getID(), true, 2);
        $this->createMessage($users_id, $ticket, ITILFollowup::class, $followup->getID(), false, 4);

        $task = $this->createMock(CronTask::class);
        $task->expects($this->once())->method('addVolume')->with(2);
        UnreadItem::cronCleanOldItems($task);
    }

    public function testPurgeTimelineItemDeletesItsMessages(): void
    {
        $this->login();

        [$ticket, $followup] = $this->createTicketWithFollowup();
        [, $other_followup] = $this->createTicketWithFollowup();
        $users_id = getItemByTypeName(User::class, 'post-only', true);
        $message_id = $this->createMessage($users_id, $ticket, ITILFollowup::class, $followup->getID());
        $other_message_id = $this->createMessage($users_id, $ticket, ITILFollowup::class, $other_followup->getID());

        $this->assertTrue($followup->delete(['id' => $followup->getID()], true));

        $this->assertFalse((new UnreadItem())->getFromDB($message_id));
        $this->assertTrue((new UnreadItem())->getFromDB($other_message_id));
    }

    public function testPurgeITILObjectDeletesItsMessages(): void
    {
        $this->login();

        [$ticket] = $this->createTicketWithFollowup();
        [$other_ticket] = $this->createTicketWithFollowup();
        $users_id = getItemByTypeName(User::class, 'post-only', true);
        // The followup does not exist: only the link to the parent ticket can delete this message
        $message_id = $this->createMessage($users_id, $ticket, ITILFollowup::class, 999999);
        $other_message_id = $this->createMessage($users_id, $other_ticket, ITILFollowup::class, 999999);

        $this->assertTrue($ticket->delete(['id' => $ticket->getID()], true));

        $this->assertFalse((new UnreadItem())->getFromDB($message_id));
        $this->assertTrue((new UnreadItem())->getFromDB($other_message_id));
    }

    public function testPurgeRegisteredParentDeletesItsItems(): void
    {
        global $CFG_GLPI;

        $this->login();

        // Plugins can register their own parent types
        $CFG_GLPI['unread_parent_types'][] = Computer::class;

        $computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $users_id = getItemByTypeName(User::class, 'post-only', true);
        $message_id = $this->createMessage($users_id, $computer, ITILFollowup::class, 999999);

        $this->assertTrue($computer->delete(['id' => $computer->getID()], true));

        $this->assertFalse((new UnreadItem())->getFromDB($message_id));
    }

    public function testPurgeUnregisteredTypeKeepsItems(): void
    {
        $this->login();

        $computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $users_id = getItemByTypeName(User::class, 'post-only', true);
        $message_id = $this->createMessage($users_id, $computer, Computer::class, $computer->getID());

        $this->assertTrue($computer->delete(['id' => $computer->getID()], true));

        $this->assertTrue((new UnreadItem())->getFromDB($message_id));
    }

    public function testPurgeUserDeletesItsMessages(): void
    {
        $this->login();

        [$ticket, $followup] = $this->createTicketWithFollowup();
        $user = $this->createItem(User::class, ['name' => __FUNCTION__]);
        $message_id = $this->createMessage($user->getID(), $ticket, ITILFollowup::class, $followup->getID());
        $other_message_id = $this->createMessage(
            getItemByTypeName(User::class, 'post-only', true),
            $ticket,
            ITILFollowup::class,
            $followup->getID()
        );

        $this->assertTrue($user->delete(['id' => $user->getID()], true));

        $this->assertFalse((new UnreadItem())->getFromDB($message_id));
        $this->assertTrue((new UnreadItem())->getFromDB($other_message_id));
    }

    public function testFollowupCreatesItemsForActors(): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_PER_USER, self::ALL_ACTOR_TYPES);

        $ticket = $this->createTicketWithActors();
        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Followup',
        ]);

        $items = (new UnreadItem())->find(['itemtype' => ITILFollowup::class, 'items_id' => $followup->getID()]);
        $this->assertEqualsCanonicalizing(
            [$this->getUserId('post-only'), $this->getUserId('tech'), $this->getUserId('normal')],
            array_column($items, 'users_id')
        );
        foreach ($items as $item) {
            $this->assertSame(Ticket::class, $item['itemtype_parent']);
            $this->assertSame($ticket->getID(), $item['items_id_parent']);
            $this->assertSame(Session::getCurrentTime(), $item['date']);
            $this->assertSame(0, $item['is_read']);
        }
    }

    public static function actorTypesProvider(): iterable
    {
        yield 'requester' => [[CommonITILActor::REQUESTER], ['post-only']];
        yield 'technician' => [[CommonITILActor::ASSIGN], ['tech']];
        yield 'observer' => [[CommonITILActor::OBSERVER], ['normal']];
        yield 'requester and observer' => [[CommonITILActor::REQUESTER, CommonITILActor::OBSERVER], ['post-only', 'normal']];
        yield 'none' => [[], []];
    }

    /**
     * @param int[]    $actor_types
     * @param string[] $expected_users
     */
    #[DataProvider('actorTypesProvider')]
    public function testPerUserModeOnlyNotifiesCheckedActorTypes(array $actor_types, array $expected_users): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_PER_USER, $actor_types);

        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $this->createTicketWithActors()->getID(),
            'content'  => 'Followup',
        ]);

        $this->assertEqualsCanonicalizing(
            array_map($this->getUserId(...), $expected_users),
            array_column($this->getUnreadItems($followup), 'users_id')
        );
    }

    public function testDisabledModeCreatesNothing(): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_DISABLED, self::ALL_ACTOR_TYPES);

        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $this->createTicketWithActors()->getID(),
            'content'  => 'Followup',
        ]);

        $this->assertSame([], $this->getUnreadItems($followup));
    }

    public function testGlobalModeFromHelpdeskCreatesOneCollectiveItem(): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_GLOBAL, []);
        $ticket = $this->createTicketWithActors();

        $this->login('post-only', 'postonly');
        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Requester answer',
        ]);

        $this->assertSame([0], array_column($this->getUnreadItems($followup), 'users_id'));
    }

    public function testGlobalModeFromCentralNotifiesRequesters(): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_GLOBAL, []);

        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $this->createTicketWithActors()->getID(),
            'content'  => 'Technician answer',
        ]);

        $this->assertSame(
            [$this->getUserId('post-only')],
            array_column($this->getUnreadItems($followup), 'users_id')
        );
    }

    public function testGlobalModeRequesterAnswerByMailCreatesOneCollectiveItem(): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_GLOBAL, []);

        // Followup written by the requester while someone else is logged in (e.g. mail collector)
        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $this->createTicketWithActors()->getID(),
            'content'  => 'Requester answer by mail',
            'users_id' => $this->getUserId('post-only'),
        ]);

        $this->assertSame([0], array_column($this->getUnreadItems($followup), 'users_id'));
    }

    public function testItemAuthorIsNotNotified(): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_PER_USER, self::ALL_ACTOR_TYPES);

        // Followup written by the requester while someone else is logged in (e.g. mail collector)
        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $this->createTicketWithActors()->getID(),
            'content'  => 'Answer by mail',
            'users_id' => $this->getUserId('post-only'),
        ]);

        $this->assertEqualsCanonicalizing(
            [$this->getUserId('tech'), $this->getUserId('normal')],
            array_column($this->getUnreadItems($followup), 'users_id')
        );
    }

    public static function privateItemsProvider(): iterable
    {
        yield 'followup' => [ITILFollowup::class];
        yield 'ticket task' => [TicketTask::class];
        yield 'document' => [Document_Item::class];
    }

    /**
     * @param class-string<CommonDBTM> $item_class
     */
    #[DataProvider('privateItemsProvider')]
    public function testPrivateItemOnlyNotifiesUsersAllowedToSeeIt(string $item_class): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_PER_USER, self::ALL_ACTOR_TYPES);
        $ticket = $this->createTicketWithActors();

        // The form posts every value as a string
        $item = $this->createPrivateItem($item_class, $ticket, '1');
        $this->assertSame(
            [$this->getUserId('tech')],
            array_column($this->getUnreadItems($item), 'users_id'),
            'Only the technician profile is allowed to see private items, not the self-service requester nor the observer'
        );

        $item = $this->createPrivateItem($item_class, $ticket, '0');
        $this->assertEqualsCanonicalizing(
            [$this->getUserId('post-only'), $this->getUserId('tech'), $this->getUserId('normal')],
            array_column($this->getUnreadItems($item), 'users_id'),
            'Public items notify every actor'
        );
    }

    public function testPrivateTaskNotifiesItsTechnicianAndAllowedGroupMembers(): void
    {
        global $DB;

        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_PER_USER, self::ALL_ACTOR_TYPES);
        $ticket = $this->createTicketWithActors();
        $normal_id = $this->getUserId('normal');

        // The observer profile of "normal" only sees public tasks
        $task = $this->createItem(TicketTask::class, [
            'tickets_id'    => $ticket->getID(),
            'content'       => 'Task assigned to normal',
            'is_private'    => '1',
            'users_id_tech' => (string) $normal_id,
        ]);
        $this->assertEqualsCanonicalizing(
            [$this->getUserId('tech'), $normal_id],
            array_column($this->getUnreadItems($task), 'users_id'),
            'The technician of a private task can see it'
        );

        $group = $this->createItem(Group::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->createItem(Group_User::class, [
            'groups_id' => $group->getID(),
            'users_id'  => $normal_id,
        ]);
        $task = $this->createItem(TicketTask::class, [
            'tickets_id'     => $ticket->getID(),
            'content'        => 'Task assigned to the group of normal',
            'is_private'     => '1',
            'groups_id_tech' => (string) $group->getID(),
        ]);
        $this->assertSame(
            [$this->getUserId('tech')],
            array_column($this->getUnreadItems($task), 'users_id'),
            'A group member needs the right to see the private tasks of its groups'
        );

        $DB->update(ProfileRight::getTable(), [
            'rights' => CommonITILTask::SEEPUBLIC | CommonITILTask::SEEPRIVATEGROUPS,
        ], [
            'profiles_id' => getItemByTypeName(Profile::class, 'Observer', true),
            'name'        => CommonITILTask::$rightname,
        ]);
        $task = $this->createItem(TicketTask::class, [
            'tickets_id'     => $ticket->getID(),
            'content'        => 'Task assigned to the group of normal',
            'is_private'     => '1',
            'groups_id_tech' => (string) $group->getID(),
        ]);
        $this->assertEqualsCanonicalizing(
            [$this->getUserId('tech'), $normal_id],
            array_column($this->getUnreadItems($task), 'users_id'),
            'A group member allowed to see the private tasks of its groups can see it'
        );
    }

    public function testPrivateItemInGlobalModeFromCentralCreatesNothing(): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_GLOBAL, []);

        $followup = $this->createPrivateItem(ITILFollowup::class, $this->createTicketWithActors(), '1');

        $this->assertSame([], $this->getUnreadItems($followup));
    }

    public static function timelineItemsProvider(): iterable
    {
        yield 'ticket task' => [Ticket::class, TicketTask::class, ['content' => 'Task']];
        yield 'ticket solution' => [Ticket::class, ITILSolution::class, ['content' => 'Solution']];
        yield 'change followup' => [Change::class, ITILFollowup::class, ['content' => 'Followup']];
        yield 'change task' => [Change::class, ChangeTask::class, ['content' => 'Task']];
        yield 'problem followup' => [Problem::class, ITILFollowup::class, ['content' => 'Followup']];
        yield 'problem task' => [Problem::class, ProblemTask::class, ['content' => 'Task']];
    }

    /**
     * @param class-string<CommonITILObject> $parent_class
     * @param class-string<CommonDBTM>       $item_class
     * @param array<string, mixed>           $input
     */
    #[DataProvider('timelineItemsProvider')]
    public function testTimelineItemCreatesItems(string $parent_class, string $item_class, array $input): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_PER_USER, [CommonITILActor::REQUESTER]);

        $parent = $this->createTicketWithActors($parent_class);
        if (is_a($item_class, CommonITILTask::class, true)) {
            $input[$parent_class::getForeignKeyField()] = $parent->getID();
        } else {
            $input['itemtype'] = $parent_class;
            $input['items_id'] = $parent->getID();
        }
        $item = $this->createItem($item_class, $input);

        $items = $this->getUnreadItems($item);
        $this->assertSame([$this->getUserId('post-only')], array_column($items, 'users_id'));
        $this->assertSame([$parent_class], array_column($items, 'itemtype_parent'));
        $this->assertSame([$parent->getID()], array_column($items, 'items_id_parent'));
    }

    public function testDocumentCreatesItemsOnlyWhenLinkedToITILObject(): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_PER_USER, [CommonITILActor::REQUESTER]);

        $document = $this->createItem(Document::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $ticket_link = $this->createItem(Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => Ticket::class,
            'items_id'     => $this->createTicketWithActors()->getID(),
        ]);
        $computer_link = $this->createItem(Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => Computer::class,
            'items_id'     => getItemByTypeName(Computer::class, '_test_pc01', true),
        ]);
        // Inline image of a ticket content, not displayed in the timeline
        $inline_link = $this->createItem(Document_Item::class, [
            'documents_id'      => $document->getID(),
            'itemtype'          => Ticket::class,
            'items_id'          => $this->createTicketWithActors()->getID(),
            'timeline_position' => CommonITILObject::NO_TIMELINE,
        ]);

        $this->assertSame(
            [$this->getUserId('post-only')],
            array_column($this->getUnreadItems($ticket_link), 'users_id')
        );
        $this->assertSame([], $this->getUnreadItems($computer_link));
        $this->assertSame([], $this->getUnreadItems($inline_link));
    }

    public function testValidationCreatesItemsOnlyOnAnswer(): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_PER_USER, [CommonITILActor::REQUESTER]);

        $validation = $this->createItem(TicketValidation::class, [
            'tickets_id'      => $this->createTicketWithActors()->getID(),
            'itemtype_target' => User::class,
            'items_id_target' => Session::getLoginUserID(),
        ]);
        $this->assertSame([], $this->getUnreadItems($validation), 'Approval request must not create items');

        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'comment_submission' => 'Please check',
        ]);
        $this->assertSame([], $this->getUnreadItems($validation), 'Update without answer must not create items');

        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'status'            => CommonITILValidation::ACCEPTED,
            'users_id_validate' => Session::getLoginUserID(),
        ]);
        $this->assertSame(
            [$this->getUserId('post-only')],
            array_column($this->getUnreadItems($validation), 'users_id')
        );

        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'status'             => CommonITILValidation::REFUSED,
            'comment_validation' => 'Changed my mind',
        ]);
        $this->assertSame(
            [$this->getUserId('post-only')],
            array_column($this->getUnreadItems($validation), 'users_id'),
            'Changing the answer must not duplicate items'
        );

        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'status' => CommonITILValidation::WAITING,
        ]);
        $this->assertSame([], $this->getUnreadItems($validation), 'Answer reset to waiting must remove the items');

        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'status' => CommonITILValidation::ACCEPTED,
        ]);
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_PER_USER, []);
        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'status'             => CommonITILValidation::REFUSED,
            'comment_validation' => 'Changed my mind again',
        ]);
        $this->assertSame([], $this->getUnreadItems($validation), 'Answer changed with no recipient left must remove the items');
    }

    public function testValidationAnswerFromFormCreatesItems(): void
    {
        $this->login();
        $this->setUnreadSettings(Entity::UNREAD_ITEMS_PER_USER, [CommonITILActor::REQUESTER]);

        $validation = $this->createItem(TicketValidation::class, [
            'tickets_id'      => $this->createTicketWithActors()->getID(),
            'itemtype_target' => User::class,
            'items_id_target' => Session::getLoginUserID(),
        ]);
        // The form posts every value as a string
        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'status'            => (string) CommonITILValidation::ACCEPTED,
            'users_id_validate' => (string) Session::getLoginUserID(),
        ]);

        $this->assertSame(
            [$this->getUserId('post-only')],
            array_column($this->getUnreadItems($validation), 'users_id')
        );
    }

    public function testVisibleCriteriaReturnsOwnAndCollectiveItemsInCentral(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $own_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());
        $collective_id = $this->createMessage(0, $ticket, ITILFollowup::class, $followup->getID());
        $other_id = $this->createMessage($this->getUserId('normal'), $ticket, ITILFollowup::class, $followup->getID());

        $this->login('tech', 'tech');
        $visible_ids = $this->getVisibleUnreadIds();

        $this->assertContains($own_id, $visible_ids);
        $this->assertContains($collective_id, $visible_ids);
        $this->assertNotContains($other_id, $visible_ids);
    }

    public function testVisibleCriteriaIgnoresCollectiveItemsInHelpdesk(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $own_id = $this->createMessage($this->getUserId('post-only'), $ticket, ITILFollowup::class, $followup->getID());
        $collective_id = $this->createMessage(0, $ticket, ITILFollowup::class, $followup->getID());

        $this->login('post-only', 'postonly');
        $visible_ids = $this->getVisibleUnreadIds();

        $this->assertContains($own_id, $visible_ids);
        $this->assertNotContains($collective_id, $visible_ids);
    }

    /**
     * @return iterable<string, array{class-string<CommonITILObject>, class-string<CommonDBTM>}>
     */
    public static function privateItemsVisibilityProvider(): iterable
    {
        yield 'ticket followup' => [Ticket::class, ITILFollowup::class];
        yield 'change followup' => [Change::class, ITILFollowup::class];
        yield 'ticket task' => [Ticket::class, TicketTask::class];
        yield 'change task' => [Change::class, ChangeTask::class];
        yield 'problem task' => [Problem::class, ProblemTask::class];
        yield 'ticket document' => [Ticket::class, Document_Item::class];
    }

    /**
     * @param class-string<CommonITILObject> $parent_class
     * @param class-string<CommonDBTM> $item_class
     */
    #[DataProvider('privateItemsVisibilityProvider')]
    public function testVisibleCriteriaHidesPrivateItemsFromUsersNotAllowedToSeeThem(string $parent_class, string $item_class): void
    {
        $this->login();
        $parent = $this->createTicketWithActors($parent_class);
        $public = $this->createPrivateItem($item_class, $parent, '0');
        $private = $this->createPrivateItem($item_class, $parent, '1');
        $users_id = $this->getUserId('normal');
        $public_id = $this->createMessage($users_id, $parent, $item_class, $public->getID());
        $private_id = $this->createMessage($users_id, $parent, $item_class, $private->getID());
        $collective_private_id = $this->createMessage(0, $parent, $item_class, $private->getID());

        // The observer profile can see public items only
        $this->login('normal', 'normal');
        $visible_ids = $this->getVisibleUnreadIds();

        $this->assertContains($public_id, $visible_ids);
        $this->assertNotContains($private_id, $visible_ids);
        $this->assertNotContains($collective_private_id, $visible_ids);
    }

    /**
     * @return iterable<string, array{class-string<CommonDBTM>}>
     */
    public static function entityRestrictedItemsProvider(): iterable
    {
        yield 'followup' => [ITILFollowup::class];
        yield 'task' => [TicketTask::class];
        yield 'document' => [Document_Item::class];
        yield 'solution' => [ITILSolution::class];
        yield 'validation' => [TicketValidation::class];
    }

    /**
     * @param class-string<CommonDBTM> $item_class
     */
    #[DataProvider('entityRestrictedItemsProvider')]
    public function testVisibleCriteriaHidesItemsOfInaccessibleEntities(string $item_class): void
    {
        $this->login();
        $ticket = $this->createItem(Ticket::class, [
            'name'               => __FUNCTION__,
            'content'            => 'Content',
            'entities_id'        => getItemByTypeName(Entity::class, '_test_child_2', true),
            '_users_id_assign'   => $this->getUserId('tech'),
        ]);
        $item = $this->createTimelineItem($item_class, $ticket);
        $own_id = $this->createMessage($this->getUserId('tech'), $ticket, $item_class, $item->getID());
        $collective_id = $this->createMessage(0, $ticket, $item_class, $item->getID());

        $this->login('tech', 'tech');
        $this->setEntity('_test_child_2', false);
        $visible_ids = $this->getVisibleUnreadIds();
        $this->assertContains($own_id, $visible_ids, 'Item must be visible from its entity');
        $this->assertContains($collective_id, $visible_ids, 'Item must be visible from its entity');

        $this->setEntity('_test_child_1', false);
        $visible_ids = $this->getVisibleUnreadIds();
        $this->assertNotContains($own_id, $visible_ids);
        $this->assertNotContains($collective_id, $visible_ids);
    }

    public function testVisibleCriteriaHidesPrivateTasksOfTheirAuthorInHelpdesk(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $task = $this->createItem(TicketTask::class, [
            'tickets_id'    => $ticket->getID(),
            'content'       => 'Private task',
            'is_private'    => 1,
            'users_id'      => $this->getUserId('post-only'),
            'users_id_tech' => $this->getUserId('post-only'),
        ]);
        $message_id = $this->createMessage($this->getUserId('post-only'), $ticket, TicketTask::class, $task->getID());

        // The timeline only shows their own private tasks to authors and technicians in central
        $this->login('post-only', 'postonly');
        $this->assertNotContains($message_id, $this->getVisibleUnreadIds());
    }

    public function testVisibleCriteriaShowsPrivateGroupTasksOnlyWithTheRight(): void
    {
        global $DB;

        $this->login();
        $ticket = $this->createTicketWithActors();
        $group = $this->createItem(Group::class, ['name' => __FUNCTION__]);
        $this->createItem(Group_User::class, [
            'groups_id' => $group->getID(),
            'users_id'  => $this->getUserId('normal'),
        ]);
        $task = $this->createItem(TicketTask::class, [
            'tickets_id'     => $ticket->getID(),
            'content'        => 'Private task of the group',
            'is_private'     => 1,
            'groups_id_tech' => $group->getID(),
        ]);
        $message_id = $this->createMessage($this->getUserId('normal'), $ticket, TicketTask::class, $task->getID());

        // The observer profile can only see public tasks
        $this->login('normal', 'normal');
        $this->assertNotContains($message_id, $this->getVisibleUnreadIds());

        $DB->update(ProfileRight::getTable(), [
            'rights' => CommonITILTask::SEEPUBLIC | CommonITILTask::SEEPRIVATEGROUPS,
        ], [
            'profiles_id' => getItemByTypeName(Profile::class, 'Observer', true),
            'name'        => CommonITILTask::$rightname,
        ]);
        $this->login('normal', 'normal');
        $this->assertContains($message_id, $this->getVisibleUnreadIds());
    }

    public function testVisibleCriteriaHidesPrivateGroupTasksInHelpdesk(): void
    {
        global $DB;

        $this->login();
        $ticket = $this->createTicketWithActors();
        $group = $this->createItem(Group::class, ['name' => __FUNCTION__]);
        $this->createItem(Group_User::class, [
            'groups_id' => $group->getID(),
            'users_id'  => $this->getUserId('post-only'),
        ]);
        $task = $this->createItem(TicketTask::class, [
            'tickets_id'     => $ticket->getID(),
            'content'        => 'Private task of the group',
            'is_private'     => 1,
            'groups_id_tech' => $group->getID(),
        ]);
        $message_id = $this->createMessage($this->getUserId('post-only'), $ticket, TicketTask::class, $task->getID());
        $DB->update(ProfileRight::getTable(), [
            'rights' => CommonITILTask::SEEPUBLIC | CommonITILTask::SEEPRIVATEGROUPS,
        ], [
            'profiles_id' => getItemByTypeName(Profile::class, 'Self-Service', true),
            'name'        => CommonITILTask::$rightname,
        ]);

        // The timeline only shows the private tasks of the user groups in central
        $this->login('post-only', 'postonly');
        $this->assertNotContains($message_id, $this->getVisibleUnreadIds());
    }

    public function testVisibleCriteriaShowsPublicDocumentsInHelpdesk(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $public = $this->createPrivateItem(Document_Item::class, $ticket, '0');
        $private = $this->createPrivateItem(Document_Item::class, $ticket, '1');
        $public_id = $this->createMessage($this->getUserId('post-only'), $ticket, Document_Item::class, $public->getID());
        $private_id = $this->createMessage($this->getUserId('post-only'), $ticket, Document_Item::class, $private->getID());

        // Self-Service has no right on the documents module, but the timeline still shows the public documents
        $this->login('post-only', 'postonly');
        $visible_ids = $this->getVisibleUnreadIds();

        $this->assertContains($public_id, $visible_ids);
        $this->assertNotContains($private_id, $visible_ids);
    }

    /**
     * @return iterable<string, array{class-string<CommonDBTM>}>
     */
    public static function parentVisibilityProvider(): iterable
    {
        yield 'followup' => [ITILFollowup::class];
        yield 'task' => [TicketTask::class];
        yield 'document' => [Document_Item::class];
        yield 'solution' => [ITILSolution::class];
        yield 'validation' => [TicketValidation::class];
    }

    /**
     * @param class-string<CommonDBTM> $item_class
     */
    #[DataProvider('parentVisibilityProvider')]
    public function testVisibleCriteriaHidesCollectiveItemsOfTicketsTheUserCannotView(string $item_class): void
    {
        global $DB;

        $this->login();
        $own_ticket = $this->createTicketWithActors();
        $other_ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => 'Content',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $own_item = $this->createTimelineItem($item_class, $own_ticket);
        $other_item = $this->createTimelineItem($item_class, $other_ticket);
        $own_id = $this->createMessage(0, $own_ticket, $item_class, $own_item->getID());
        $other_id = $this->createMessage(0, $other_ticket, $item_class, $other_item->getID());

        // The observer only sees the tickets they are an actor of
        $DB->update(ProfileRight::getTable(), [
            'rights' => Ticket::READMY,
        ], [
            'profiles_id' => getItemByTypeName(Profile::class, 'Observer', true),
            'name'        => Ticket::$rightname,
        ]);
        $this->login('normal', 'normal');
        $visible_ids = $this->getVisibleUnreadIds();

        $this->assertContains($own_id, $visible_ids);
        $this->assertNotContains($other_id, $visible_ids);
    }

    public function testMarkAsReadMarksOnlyTheItemsOfTheParentAndTheCurrentUser(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $other_ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $other_followup = $this->createTimelineItem(ITILFollowup::class, $other_ticket);
        $own_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());
        $collective_id = $this->createMessage(0, $ticket, ITILFollowup::class, $followup->getID());
        $other_user_id = $this->createMessage($this->getUserId('normal'), $ticket, ITILFollowup::class, $followup->getID());
        $other_ticket_id = $this->createMessage($this->getUserId('tech'), $other_ticket, ITILFollowup::class, $other_followup->getID());

        $this->login('tech', 'tech');
        UnreadItem::markAsRead(UnreadItem::getUnreadIdsForParent($ticket));

        $this->assertTrue($this->isRead($own_id));
        // Global mode: the collective item is read for everyone as soon as someone opens the ticket
        $this->assertTrue($this->isRead($collective_id));
        $this->assertFalse($this->isRead($other_user_id));
        $this->assertFalse($this->isRead($other_ticket_id));
    }

    public function testMarkAsReadKeepsItemsTheUserCannotSee(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $private_followup = $this->createPrivateItem(ITILFollowup::class, $ticket, '1');
        $collective_id = $this->createMessage(0, $ticket, ITILFollowup::class, $private_followup->getID());

        // The observer profile cannot see private followups: the item stays unread for the others
        $this->login('normal', 'normal');
        UnreadItem::markAsRead(UnreadItem::getUnreadIdsForParent($ticket));

        $this->assertFalse($this->isRead($collective_id));
    }

    public function testMarkAsReadWritesNothingOnAReplica(): void
    {
        global $DB;

        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $message_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());

        $this->login('tech', 'tech');
        $replica = new \ReflectionProperty($DB, 'replica');
        $replica->setValue($DB, true);
        try {
            UnreadItem::markAsRead(UnreadItem::getUnreadIdsForParent($ticket));
        } finally {
            $replica->setValue($DB, false);
        }

        $this->assertFalse($this->isRead($message_id));
    }

    public function testMarkAsReadReturnsTheNumberOfItemsActuallyMarked(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $other_followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearUnreadItems($ticket);
        $first_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());
        $second_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $other_followup->getID());

        $this->login('tech', 'tech');
        $unread_ids = UnreadItem::getUnreadIdsForParent($ticket);
        // read meanwhile in another browser tab: the tabs must not take it off their badge twice
        UnreadItem::markAsRead([$first_id]);

        $this->assertSame(1, UnreadItem::markAsRead($unread_ids));
        $this->assertTrue($this->isRead($second_id));
        $this->assertSame(0, UnreadItem::markAsRead($unread_ids));
    }

    public function testMarkAsReadKeepsItemsAddedAfterReadingTheIds(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $shown_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());

        $this->login('tech', 'tech');
        $unread_ids = UnreadItem::getUnreadIdsForParent($ticket);
        // Followup added by someone else while the ticket is displayed
        $new_followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $new_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $new_followup->getID());
        UnreadItem::markAsRead($unread_ids);

        $this->assertTrue($this->isRead($shown_id));
        $this->assertFalse($this->isRead($new_id));
    }

    /**
     * @return iterable<string, array{class-string<CommonITILObject>}>
     */
    public static function parentTypesProvider(): iterable
    {
        yield 'ticket' => [Ticket::class];
        yield 'change' => [Change::class];
        yield 'problem' => [Problem::class];
    }

    /**
     * @param class-string<CommonITILObject> $parent_class
     */
    #[DataProvider('parentTypesProvider')]
    public function testDisplayFromCentralMarksItemsAsRead(string $parent_class): void
    {
        $this->login();
        $parent = $this->createTicketWithActors($parent_class);
        $followup = $this->createTimelineItem(ITILFollowup::class, $parent);
        $own_id = $this->createMessage($this->getUserId('tech'), $parent, ITILFollowup::class, $followup->getID());
        $collective_id = $this->createMessage(0, $parent, ITILFollowup::class, $followup->getID());

        $this->login('tech', 'tech');
        $this->assertSame('central', Session::getCurrentInterface());
        ob_start();
        CommonGLPI::displayStandardTab($parent, $parent_class . '$main');
        ob_end_clean();

        $this->assertTrue($this->isRead($own_id));
        $this->assertTrue($this->isRead($collective_id));
    }

    public function testDisplayOfAnotherTabKeepsItemsUnread(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $message_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());

        // The items are read when the timeline is shown, not when the ticket opens on another tab
        $this->login('tech', 'tech');
        ob_start();
        CommonGLPI::displayStandardTab($ticket, 'Log$1');
        ob_end_clean();

        $this->assertFalse($this->isRead($message_id));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function helpdeskPropertiesProvider(): iterable
    {
        yield 'with properties panel' => [1];
        yield 'without properties panel' => [0];
    }

    #[DataProvider('helpdeskPropertiesProvider')]
    public function testDisplayFromHelpdeskMarksItemsAsRead(int $show_properties): void
    {
        $this->login();
        $this->updateItem(Entity::class, $this->getTestRootEntity(true), [
            'show_tickets_properties_on_helpdesk' => $show_properties,
        ]);
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $own_id = $this->createMessage($this->getUserId('post-only'), $ticket, ITILFollowup::class, $followup->getID());
        $collective_id = $this->createMessage(0, $ticket, ITILFollowup::class, $followup->getID());

        $this->login('post-only', 'postonly');
        $this->assertSame('helpdesk', Session::getCurrentInterface());
        ob_start();
        CommonGLPI::displayStandardTab($ticket, Ticket::class . '$main');
        ob_end_clean();

        $this->assertTrue($this->isRead($own_id));
        // Collective items are only for the central interface
        $this->assertFalse($this->isRead($collective_id));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function timelineOrderProvider(): iterable
    {
        // Natural order: the line is just before the oldest unread entry
        yield 'natural order' => [CommonITILObject::TIMELINE_ORDER_NATURAL, -1];
        // Reverse order: the line is just after the oldest unread entry, below the newer ones
        yield 'reverse order' => [CommonITILObject::TIMELINE_ORDER_REVERSE, 1];
    }

    #[DataProvider('timelineOrderProvider')]
    public function testTimelineShowsNewMessagesLineNextToTheOldestUnreadEntry(string $order, int $offset): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followups = [];
        foreach (['2026-01-01 10:00:00', '2026-01-02 10:00:00', '2026-01-03 10:00:00'] as $date) {
            $followups[] = $this->createTimelineItem(ITILFollowup::class, $ticket, ['date' => $date]);
        }
        $this->clearUnreadItems($ticket);
        $users_id = $this->getUserId('tech');
        // The first followup is read, the two others are not
        $this->createMessage($users_id, $ticket, ITILFollowup::class, $followups[0]->getID(), true);
        $this->createMessage($users_id, $ticket, ITILFollowup::class, $followups[1]->getID());
        $this->createMessage(0, $ticket, ITILFollowup::class, $followups[2]->getID());

        $this->login('tech', 'tech');
        $_SESSION['glpitimeline_order'] = $order;
        $blocks = $this->getTimelineBlocks($ticket);

        $this->assertSame(1, array_count_values($blocks)['separator'] ?? 0);
        $oldest_unread = array_search('ITILFollowup_' . $followups[1]->getID(), $blocks, true);
        $this->assertIsInt($oldest_unread);
        $this->assertSame('separator', $blocks[$oldest_unread + $offset]);
    }

    public function testTimelineShowsNewMessagesLineBeforeTheValidationAnswer(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $validation = $this->createTimelineItem(TicketValidation::class, $ticket);
        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'status'            => CommonITILValidation::ACCEPTED,
            'users_id_validate' => Session::getLoginUserID(),
        ]);
        $this->clearUnreadItems($ticket);
        $this->createMessage($this->getUserId('tech'), $ticket, TicketValidation::class, $validation->getID());

        $this->login('tech', 'tech');
        $_SESSION['glpitimeline_order'] = CommonITILObject::TIMELINE_ORDER_NATURAL;
        $blocks = $this->getTimelineBlocks($ticket);

        // The request and the answer share the same anchor: the unread item is the answer
        $answer = array_search('TicketValidation_' . $validation->getID(), $blocks, true);
        $this->assertIsInt($answer);
        $this->assertSame('separator', $blocks[$answer - 1]);
        $this->assertSame(1, array_count_values($blocks)['separator'] ?? 0);
    }

    public function testTimelineShowsNewMessagesLineBeforeAnUnreadDocument(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $document_item = $this->createPrivateItem(Document_Item::class, $ticket, '0');
        $this->clearUnreadItems($ticket);
        $this->createMessage($this->getUserId('tech'), $ticket, Document_Item::class, $document_item->getID());

        $this->login('tech', 'tech');
        $_SESSION['glpitimeline_order'] = CommonITILObject::TIMELINE_ORDER_NATURAL;
        $blocks = $this->getTimelineBlocks($ticket);

        // The timeline entry of a document is identified by the document id, not by the link id
        $document = array_search('Document_Item_' . $document_item->fields['documents_id'], $blocks, true);
        $this->assertIsInt($document);
        $this->assertSame('separator', $blocks[$document - 1]);
    }

    public static function timelineFilterClassesProvider(): iterable
    {
        yield 'todo task' => [TicketTask::class, ['ITILTask', 'todo']];
        yield 'validation answer' => [TicketValidation::class, ['ITILValidation', 'validation-answer']];
    }

    /**
     * @param class-string<CommonDBTM> $item_class
     * @param string[] $expected_classes
     */
    #[DataProvider('timelineFilterClassesProvider')]
    public function testNewMessagesLineIsHiddenWithItsEntryByTheTimelineFilters(string $item_class, array $expected_classes): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        if ($item_class === TicketTask::class) {
            $item = $this->createTimelineItem(TicketTask::class, $ticket, ['state' => Planning::TODO]);
        } else {
            $item = $this->createTimelineItem(TicketValidation::class, $ticket);
            $this->updateItem(TicketValidation::class, $item->getID(), [
                'status'            => CommonITILValidation::ACCEPTED,
                'users_id_validate' => Session::getLoginUserID(),
            ]);
        }
        $this->clearUnreadItems($ticket);
        $this->createMessage($this->getUserId('tech'), $ticket, $item_class, $item->getID());

        $this->login('tech', 'tech');
        ob_start();
        CommonGLPI::displayStandardTab($ticket, Ticket::class . '$main');
        $html = (string) ob_get_clean();

        // The filters and the TODO mode show and hide the entries by their ".timeline-item" classes
        $line = (new Crawler($html))->filter('[data-testid="timeline-new-messages"]');
        $this->assertCount(1, $line);
        $classes = explode(' ', (string) $line->attr('class'));
        $this->assertContains('timeline-item', $classes);
        foreach ($expected_classes as $expected_class) {
            $this->assertContains($expected_class, $classes);
        }
    }

    public function testTimelineShowsNoNewMessagesLineWhenEverythingIsRead(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearUnreadItems($ticket);
        $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID(), true);

        $this->login('tech', 'tech');
        $blocks = $this->getTimelineBlocks($ticket);

        $this->assertContains('ITILFollowup_' . $followup->getID(), $blocks);
        $this->assertNotContains('separator', $blocks);
    }

    public function testTimelineStillShowsNewMessagesLineBeforeMarkingAsRead(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearUnreadItems($ticket);
        $message_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());

        // Opening the ticket shows the line, then marks the item as read: the next display has no line
        $this->login('tech', 'tech');
        $this->assertContains('separator', $this->getTimelineBlocks($ticket));
        $this->assertTrue($this->isRead($message_id));
        $this->assertNotContains('separator', $this->getTimelineBlocks($ticket));
    }

    /**
     * Timeline blocks in display order: entry anchors ("_request" added for validation requests)
     * and "separator" for the new messages line.
     *
     * @return string[]
     */
    private function getTimelineBlocks(CommonITILObject $parent): array
    {
        ob_start();
        CommonGLPI::displayStandardTab($parent, $parent::class . '$main');
        $html = (string) ob_get_clean();

        $blocks = [];
        foreach ((new Crawler($html))->filter('.itil-timeline > div') as $node) {
            if ($node->getAttribute('data-testid') === 'timeline-new-messages') {
                $blocks[] = 'separator';
            } elseif ($node->getAttribute('id') !== '') {
                $blocks[] = $node->getAttribute('id')
                    . ($node->getAttribute('data-item-action') === 'validation-request' ? '_request' : '');
            }
        }

        return $blocks;
    }

    public function testCountUnreadForParentsCountsOnlyVisibleUnreadItems(): void
    {
        $this->login();
        $two_unread = $this->createTicketWithActors();
        $one_unread = $this->createTicketWithActors();
        $none_unread = $this->createTicketWithActors();
        $followups = [
            $this->createTimelineItem(ITILFollowup::class, $two_unread),
            $this->createTimelineItem(ITILFollowup::class, $two_unread),
            $this->createTimelineItem(ITILFollowup::class, $one_unread),
            $this->createTimelineItem(ITILFollowup::class, $none_unread),
        ];
        // Private followup: the observer profile cannot see it
        $private = $this->createPrivateItem(ITILFollowup::class, $none_unread, '1');
        foreach ([$two_unread, $one_unread, $none_unread] as $ticket) {
            $this->clearUnreadItems($ticket);
        }
        $users_id = $this->getUserId('normal');
        $this->createMessage($users_id, $two_unread, ITILFollowup::class, $followups[0]->getID());
        $this->createMessage($users_id, $two_unread, ITILFollowup::class, $followups[1]->getID());
        $this->createMessage($users_id, $one_unread, ITILFollowup::class, $followups[2]->getID());
        $this->createMessage($users_id, $none_unread, ITILFollowup::class, $followups[3]->getID(), true);
        $this->createMessage($users_id, $none_unread, ITILFollowup::class, $private->getID());
        $this->createMessage($this->getUserId('tech'), $none_unread, ITILFollowup::class, $followups[3]->getID());

        $this->login('normal', 'normal');
        $counts = UnreadItem::countUnreadForParents(
            Ticket::class,
            [$two_unread->getID(), $one_unread->getID(), $none_unread->getID()]
        );
        ksort($counts);

        $this->assertSame([$two_unread->getID() => 2, $one_unread->getID() => 1], $counts);
        $this->assertSame([], UnreadItem::countUnreadForParents(Ticket::class, []));
    }

    public function testSearchShowsIndicatorOnTheTitleOfTicketsWithUnreadItems(): void
    {
        $this->login();
        $unread_ticket = $this->createTicketWithActors();
        $read_ticket = $this->createTicketWithActors();
        $private_ticket = $this->createTicketWithActors();
        foreach ([$unread_ticket, $read_ticket, $private_ticket] as $ticket) {
            $this->updateItem(Ticket::class, $ticket->getID(), ['name' => __FUNCTION__]);
        }
        $followup = $this->createTimelineItem(ITILFollowup::class, $unread_ticket);
        $read_followup = $this->createTimelineItem(ITILFollowup::class, $read_ticket);
        $private_followup = $this->createPrivateItem(ITILFollowup::class, $private_ticket, '1');
        foreach ([$unread_ticket, $read_ticket, $private_ticket] as $ticket) {
            $this->clearUnreadItems($ticket);
        }
        $users_id = $this->getUserId('normal');
        $this->createMessage($users_id, $unread_ticket, ITILFollowup::class, $followup->getID());
        $this->createMessage($users_id, $read_ticket, ITILFollowup::class, $read_followup->getID(), true);
        // The observer profile cannot see private followups: no indicator for them
        $this->createMessage($users_id, $private_ticket, ITILFollowup::class, $private_followup->getID());

        $this->login('normal', 'normal');
        $params = ['criteria' => [['field' => 1, 'searchtype' => 'contains', 'value' => __FUNCTION__]]];
        $indicators = $this->getSearchIndicators($params);

        $this->assertSame([$unread_ticket->getID() => true, $read_ticket->getID() => false, $private_ticket->getID() => false], $indicators);

        // Nothing in the exports
        $csv_indicators = $this->getSearchIndicators($params + ['display_type' => Search::CSV_OUTPUT]);
        $this->assertNotContains(true, $csv_indicators);
    }

    public function testTicketsTabOfAUserShowsIndicator(): void
    {
        $this->login();
        $unread_ticket = $this->createTicketWithActors();
        $read_ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $unread_ticket);
        $this->clearUnreadItems($unread_ticket);
        $this->clearUnreadItems($read_ticket);
        $this->createMessage($this->getUserId('tech'), $unread_ticket, ITILFollowup::class, $followup->getID());

        // Tickets tab of the requester user profile
        $this->login('tech', 'tech');
        $user = new User();
        $this->assertTrue($user->getFromDB($this->getUserId('post-only')));
        ob_start();
        Ticket::showListForItem($user);
        $html = (string) ob_get_clean();

        $crawler = new Crawler($html);
        $indicators = $crawler->filter('[data-glpi-unread-indicator]');
        $this->assertCount(1, $indicators);
        $this->assertSame('Ticket', $indicators->attr('data-glpi-unread-itemtype'));
        $this->assertSame((string) $unread_ticket->getID(), $indicators->attr('data-glpi-unread-items-id'));
        // Next to the title, before the line of the followups and tasks counts
        $this->assertSame('br', $indicators->nextAll()->first()->nodeName());
    }

    public function testDisplayTellsTheOtherBrowserTabsOnlyWhenItemsAreRead(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearUnreadItems($ticket);
        $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());

        $this->login('tech', 'tech');
        $display = function () use ($ticket): string {
            ob_start();
            CommonGLPI::displayStandardTab($ticket, Ticket::class . '$main');
            return (string) ob_get_clean();
        };

        // the number of items read is taken off the badges, without counting again
        $this->assertStringContainsString("notifyRead('Ticket', {$ticket->getID()}, 1)", $display());
        // Already read: nothing to tell
        $this->assertStringNotContainsString('notifyRead(', $display());
    }

    /**
     * For each ticket of the search results: whether its title has the unread indicator.
     *
     * @param array<string, mixed> $params
     *
     * @return array<int, bool>
     */
    private function getSearchIndicators(array $params): array
    {
        $data = Search::getDatas(Ticket::class, $params);

        $indicators = [];
        foreach ($data['data']['rows'] as $row) {
            $indicators[(int) $row['id']] = str_contains((string) ($row['Ticket_1']['displayname'] ?? ''), 'data-glpi-unread-indicator');
        }
        ksort($indicators);

        return $indicators;
    }

    /**
     * Remove the unread items created automatically when adding the timeline entries,
     * so that each test controls its own items.
     */
    public function testCountUnreadCountsOnlyTheVisibleUnreadItemsOfTheUser(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        $tech_id = $this->getUserId('tech');
        $this->createMessage($tech_id, $ticket, ITILFollowup::class, $followup->getID());
        $this->createMessage($tech_id, $ticket, ITILFollowup::class, $followup->getID(), true);
        $this->createMessage($this->getUserId('normal'), $ticket, ITILFollowup::class, $followup->getID());

        $this->login('tech', 'tech');
        $this->assertSame(1, UnreadItem::countUnread());
    }

    public function testCountUnreadStopsAboveTheMaximumOfTheBadge(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        for ($i = 0; $i < UnreadItem::BELL_MAX_COUNT + 5; $i++) {
            $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());
        }

        $this->login('tech', 'tech');
        $this->assertSame(UnreadItem::BELL_MAX_COUNT + 1, UnreadItem::countUnread());
        $this->assertStringContainsString(
            '>' . UnreadItem::BELL_MAX_COUNT . '+</span>',
            TemplateRenderer::getInstance()->render('components/unread_items/bell.html.twig', ['unread_items_count' => UnreadItem::countUnread()])
        );
    }

    public function testBellPageSkipsTheNewestItemsTheUserCanNoLongerSee(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $private_followup = $this->createPrivateItem(ITILFollowup::class, $ticket, '1');
        $this->clearAllUnreadItems();
        $post_only_id = $this->getUserId('post-only');
        $visible_ids = [];
        for ($i = 0; $i < 3; $i++) {
            $visible_ids[] = $this->createMessage($post_only_id, $ticket, ITILFollowup::class, $followup->getID());
        }
        // more hidden items than in several batches, newer than the visible ones
        for ($i = 0; $i < 120; $i++) {
            $this->createMessage($post_only_id, $ticket, ITILFollowup::class, $private_followup->getID(), $i % 2 === 0);
        }

        $this->login('post-only', 'postonly');
        $page = UnreadItem::getBellPage();
        $this->assertSame(array_reverse($visible_ids), array_map('intval', array_column($page['rows'], 'id')));
        $this->assertFalse($page['has_more']);
    }

    public function testBellPagesFollowEachOtherNewestFirst(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        $ids = [];
        for ($i = 0; $i < UnreadItem::BELL_PAGE_SIZE + 2; $i++) {
            // read and unread items are listed together
            $ids[] = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID(), $i % 2 === 0);
        }

        $this->login('tech', 'tech');
        $first_page = UnreadItem::getBellPage();
        $this->assertCount(UnreadItem::BELL_PAGE_SIZE, $first_page['rows']);
        $this->assertTrue($first_page['has_more']);

        // an item read meanwhile keeps its place: the next page has no gap and no duplicate
        UnreadItem::markAllAsRead();
        $last_row = end($first_page['rows']);
        $second_page = UnreadItem::getBellPage((int) $last_row['id']);
        $this->assertCount(2, $second_page['rows']);
        $this->assertFalse($second_page['has_more']);

        $listed_ids = array_map('intval', array_column([...$first_page['rows'], ...$second_page['rows']], 'id'));
        $this->assertSame(array_reverse($ids), $listed_ids);
    }

    public function testBellEntriesShowTheTextAuthorAndDateOfEachItem(): void
    {
        global $DB;

        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket, ['content' => 'Followup text']);
        $validation = $this->createTimelineItem(TicketValidation::class, $ticket, ['comment_submission' => 'Please approve']);
        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'status'             => CommonITILValidation::REFUSED,
            'comment_validation' => 'Refused because',
            'users_id_validate'  => Session::getLoginUserID(),
        ]);
        $document = $this->createItem(Document::class, [
            'name'        => 'Renamed document',
            'entities_id' => $ticket->fields['entities_id'],
        ]);
        // the file name is only set by an upload
        $DB->update(Document::getTable(), ['filename' => 'report.pdf'], ['id' => $document->getID()]);
        $document_item = $this->createTimelineItem(Document_Item::class, $ticket, ['documents_id' => $document->getID()]);
        $deleted_followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();

        $tech_id = $this->getUserId('tech');
        $followup_message = $this->createMessage($tech_id, $ticket, ITILFollowup::class, $followup->getID());
        $validation_message = $this->createMessage($tech_id, $ticket, TicketValidation::class, $validation->getID());
        $document_message = $this->createMessage($tech_id, $ticket, Document_Item::class, $document_item->getID(), true);
        $this->createMessage($tech_id, $ticket, ITILFollowup::class, $deleted_followup->getID());
        $this->assertTrue((new ITILFollowup())->delete(['id' => $deleted_followup->getID()], true));

        $this->login('tech', 'tech');
        $entries = array_column(UnreadItem::getBellEntries(UnreadItem::getBellPage()['rows']), null, 'id');

        // the message of the deleted followup is left out
        $this->assertSame([$document_message, $validation_message, $followup_message], array_keys($entries));

        $this->assertSame('Followup text', $entries[$followup_message]['content']);
        $this->assertSame(getItemByTypeName(User::class, TU_USER, true), $entries[$followup_message]['users_id']);
        $this->assertSame($followup->fields['date_creation'], $entries[$followup_message]['date']);
        $this->assertSame('ITIL object with actors', $entries[$followup_message]['title']);
        $this->assertSame(Ticket::getFormURLWithID($ticket->getID()), $entries[$followup_message]['link']);
        $this->assertFalse($entries[$followup_message]['is_read']);

        // an answered approval shows its answer
        $this->assertSame('Refused because', $entries[$validation_message]['content']);

        // a document shows its file name, as the timeline does
        $this->assertSame('report.pdf', $entries[$document_message]['content']);
        $this->assertTrue($entries[$document_message]['is_read']);
    }

    /**
     * The bell (pages, count, read action) shows exactly what the timeline of each parent shows to each profile
     */
    public function testBellMatchesTheTimelineOfEachProfile(): void
    {
        global $DB;

        $this->login();
        $tech_group = $this->createItem(Group::class, ['name' => __FUNCTION__ . ' tech', 'entities_id' => 0, 'is_recursive' => 1]);
        $this->createItem(Group_User::class, ['groups_id' => $tech_group->getID(), 'users_id' => $this->getUserId('tech')]);
        $requester_group = $this->createItem(Group::class, ['name' => __FUNCTION__ . ' requester', 'entities_id' => 0, 'is_recursive' => 1]);
        $this->createItem(Group_User::class, ['groups_id' => $requester_group->getID(), 'users_id' => $this->getUserId('normal')]);

        // Ticket with the 3 users as actors
        $ticket = $this->createTicketWithActors();
        $items = [
            $this->createTimelineItem(ITILFollowup::class, $ticket, ['is_private' => 0]),
            $this->createTimelineItem(ITILFollowup::class, $ticket, ['is_private' => 1]),
            $this->createTimelineItem(TicketTask::class, $ticket, ['is_private' => 0]),
            // private task of a group of the technician, written by another user
            $this->createTimelineItem(TicketTask::class, $ticket, [
                'is_private'     => 1,
                'users_id'       => $this->getUserId('glpi'),
                'users_id_tech'  => 0,
                'groups_id_tech' => $tech_group->getID(),
            ]),
            $this->createTimelineItem(Document_Item::class, $ticket),
            $this->createTimelineItem(Document_Item::class, $ticket, ['is_private' => 1]),
        ];
        $validation = $this->createTimelineItem(TicketValidation::class, $ticket);
        $this->updateItem(TicketValidation::class, $validation->getID(), [
            'status'            => CommonITILValidation::ACCEPTED,
            'users_id_validate' => $this->getUserId('glpi'),
        ]);
        $items[] = $validation;
        $items[] = $this->createTimelineItem(ITILSolution::class, $ticket);

        // Ticket of a group of the normal user, ticket in another entity without these users, change
        $group_ticket = $this->createItem(Ticket::class, [
            'name'                 => __FUNCTION__ . ' group',
            'content'              => 'Content',
            'entities_id'          => $this->getTestRootEntity(true),
            '_groups_id_requester' => $requester_group->getID(),
        ]);
        $items[] = $this->createTimelineItem(ITILFollowup::class, $group_ticket);
        $other_ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__ . ' other',
            'content'     => 'Content',
            'entities_id' => getItemByTypeName(Entity::class, '_test_child_2', true),
        ]);
        $items[] = $this->createTimelineItem(ITILFollowup::class, $other_ticket);
        $change = $this->createTicketWithActors(Change::class);
        $items[] = $this->createTimelineItem(ChangeTask::class, $change, ['is_private' => 1]);

        $parent_of = static function (CommonDBTM $item): CommonITILObject {
            $parent = match (true) {
                $item instanceof CommonITILTask       => $item->getItem(),
                $item instanceof CommonITILValidation => $item->getItem(),
                default                               => getItemForItemtype($item->fields['itemtype']),
            };
            if (!($item instanceof CommonITILTask) && !($item instanceof CommonITILValidation)) {
                $parent->getFromDB($item->fields['items_id']);
            }
            return $parent;
        };

        $this->clearAllUnreadItems();
        $rows = [];
        foreach ([0, 'post-only', 'normal', 'tech', 'glpi'] as $user) {
            $users_id = $user === 0 ? 0 : $this->getUserId($user);
            foreach ($items as $item) {
                $rows[$this->createMessage($users_id, $parent_of($item), $item::class, $item->getID())] = [$users_id, $item];
            }
        }

        $cases = [
            ['post-only', 'postonly', null],
            ['normal', 'normal', null],
            ['tech', 'tech', null],
            ['glpi', 'glpi', null],
            // the bell follows the active entity
            ['tech', 'tech', '_test_child_2'],
        ];
        foreach ($cases as [$login, $password, $active_entity]) {
            $this->login($login, $password);
            if ($active_entity !== null) {
                $this->setEntity($active_entity, false);
                $login .= ' in ' . $active_entity;
            }
            $recipients = [Session::getLoginUserID()];
            if (Session::getCurrentInterface() === 'central') {
                $recipients[] = 0;
            }

            // Expected: the rows of the user whose item is shown in the timeline of its parent
            $timelines = [];
            $expected = [];
            foreach ($rows as $id => [$users_id, $item]) {
                $parent = $parent_of($item);
                $key = $parent::class . $parent->getID();
                $timelines[$key] ??= $parent->can($parent->getID(), READ) ? $this->getTimelineKeys($parent) : [];
                if (in_array($users_id, $recipients, true) && in_array($item::class . ':' . $item->getID(), $timelines[$key], true)) {
                    $expected[] = $id;
                }
            }

            // Every page of the bell
            $shown = [];
            $before_id = null;
            do {
                $page = UnreadItem::getBellPage($before_id);
                $shown = array_merge($shown, array_map(static fn(array $row): int => (int) $row['id'], $page['rows']));
                $before_id = $page['last_id'];
            } while ($page['has_more']);

            $this->assertNotEmpty($expected, $login);
            $this->assertEqualsCanonicalizing($expected, $shown, $login);
            $this->assertSame(count($expected), UnreadItem::countUnread(), $login);

            // The read action refuses the other rows
            $controller = new BellController();
            foreach (array_diff(array_keys($rows), $expected) as $id) {
                try {
                    $controller->read($id);
                    $this->fail(sprintf('%s could read the item %d', $login, $id));
                } catch (AccessDeniedHttpException) {
                    $this->assertFalse($this->isRead($id));
                }
            }
        }
    }

    /**
     * @return string[] "itemtype:id" of the items shown in the timeline of the parent to the current user
     */
    private function getTimelineKeys(CommonITILObject $parent): array
    {
        $keys = [];
        foreach ($parent->getTimelineItems(['with_logs' => false]) as $entry) {
            $id = $entry['type'] === Document_Item::class ? $entry['item']['documents_item_id'] : $entry['item']['id'];
            $keys[] = $entry['type'] . ':' . $id;
        }

        return $keys;
    }

    public static function bellVisibilityProvider(): iterable
    {
        // updated instance: disabled on the root entity, inherited everywhere
        yield 'disabled everywhere' => [
            'modes'           => [],
            'active_entity'   => '_test_root_entity',
            'expected'        => false,
        ];
        yield 'enabled in another entity only' => [
            'modes'           => ['_test_child_2' => Entity::UNREAD_ITEMS_PER_USER],
            'active_entity'   => '_test_child_1',
            'expected'        => false,
        ];
        yield 'enabled in the active entity' => [
            'modes'           => ['_test_child_2' => Entity::UNREAD_ITEMS_GLOBAL],
            'active_entity'   => '_test_child_2',
            'expected'        => true,
        ];
        yield 'inherited from an ancestor that is not active' => [
            'modes'           => ['_test_root_entity' => Entity::UNREAD_ITEMS_PER_USER],
            'active_entity'   => '_test_child_1',
            'expected'        => true,
        ];
        yield 'disabled in the active entity, enabled in its parent' => [
            'modes'           => [
                '_test_root_entity' => Entity::UNREAD_ITEMS_PER_USER,
                '_test_child_1'     => Entity::UNREAD_ITEMS_DISABLED,
            ],
            'active_entity'   => '_test_child_1',
            'expected'        => false,
        ];
    }

    /**
     * @param array<string, int> $modes
     */
    #[DataProvider('bellVisibilityProvider')]
    public function testBellIsHiddenWhenUnreadItemsAreDisabledInTheActiveEntities(
        array $modes,
        string $active_entity,
        bool $expected,
    ): void {
        $this->login();
        $this->updateItem(Entity::class, 0, ['unread_items_mode' => Entity::UNREAD_ITEMS_DISABLED]);
        foreach ($modes as $name => $mode) {
            $this->updateItem(Entity::class, getItemByTypeName(Entity::class, $name, true), ['unread_items_mode' => $mode]);
        }
        $this->setEntity($active_entity, false);

        $this->assertSame($expected, UnreadItem::isEnabledForActiveEntities());

        // no bell and no count query in the header when disabled
        $header = new ReflectionMethod(Html::class, 'getPageHeaderTplVars');
        $this->assertSame($expected ? 'int' : 'null', get_debug_type($header->invoke(null)['unread_items_count']));
    }

    public function testBellEntriesLoadTheAuthorsWithAConstantNumberOfQueries(): void
    {
        global $DB;

        $this->login();
        $ticket = $this->createTicketWithActors();
        $tech_id = $this->getUserId('tech');

        // A followup of a different author for each entry
        $followups = [];
        for ($i = 0; $i < 5; $i++) {
            $followup = $this->createTimelineItem(ITILFollowup::class, $ticket, ['content' => 'Followup ' . $i]);
            $author = $this->createItem(User::class, ['name' => __FUNCTION__ . $i]);
            $DB->update(ITILFollowup::getTable(), ['users_id' => $author->getID()], ['id' => $followup->getID()]);
            $followups[] = $followup;
        }
        $this->clearAllUnreadItems();

        $count_queries = function () use ($DB): int {
            $get_count = static fn(): int => (int) $DB->doQuery("SHOW SESSION STATUS LIKE 'Com_stmt_execute'")->fetchAssoc()['Value'];
            $before = $get_count();
            $this->renderBellEntries();
            return $get_count() - $before;
        };

        $this->login('tech', 'tech');
        $this->createMessage($tech_id, $ticket, ITILFollowup::class, $followups[0]->getID());
        $count_queries(); // warm the caches
        $one_entry = $count_queries();

        foreach (array_slice($followups, 1) as $followup) {
            $this->createMessage($tech_id, $ticket, ITILFollowup::class, $followup->getID());
        }
        $five_entries = $count_queries();

        $this->assertSame($one_entry, $five_entries);
    }

    public function testBellEscapesTheTitleAndTheContentOfTheItems(): void
    {
        global $DB;

        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        // stored as is, as an import or a plugin could do, without the input sanitizer
        $DB->update(Ticket::getTable(), ['name' => '<img src=x onerror=alert(1)>'], ['id' => $ticket->getID()]);
        $DB->update(ITILFollowup::getTable(), ['content' => '<script>alert(2)</script>'], ['id' => $followup->getID()]);
        $this->clearAllUnreadItems();
        $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());

        $this->login('tech', 'tech');
        $html = json_decode((string) (new BellController())->entries(new Request())->getContent(), true)['html'];
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function testBellHidesTheNameOfTheAgentsWhenTheEntityAnonymizesThem(): void
    {
        global $DB;

        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        $this->createMessage($this->getUserId('post-only'), $ticket, ITILFollowup::class, $followup->getID());
        $author_name = getItemByTypeName(User::class, TU_USER)->getFriendlyName();

        // same rule as the timeline: the setting of the active entity
        $this->login('post-only', 'postonly');
        $DB->update(Entity::getTable(), ['anonymize_support_agents' => Entity::ANONYMIZE_USE_GENERIC], ['id' => Session::getActiveEntity()]);
        $html = $this->renderBellEntries();
        $this->assertStringContainsString(__('Helpdesk user'), $html);
        $this->assertStringNotContainsString($author_name, $html);
    }

    public function testMarkAllAsReadOnlyMarksTheVisibleItemsOfTheUser(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        $own_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());
        $other_id = $this->createMessage($this->getUserId('normal'), $ticket, ITILFollowup::class, $followup->getID());

        $this->login('tech', 'tech');
        $this->assertTrue(UnreadItem::markAllAsRead());
        $this->assertTrue($this->isRead($own_id));
        $this->assertFalse($this->isRead($other_id));
        // nothing left to mark
        $this->assertFalse(UnreadItem::markAllAsRead());
    }

    public function testMarkAllAsReadMarksMoreItemsThanOneBatch(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        for ($i = 0; $i < 1005; $i++) {
            $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());
        }

        $this->login('tech', 'tech');
        $this->assertTrue(UnreadItem::markAllAsRead());
        $this->assertSame(0, countElementsInTable(UnreadItem::getTable(), ['is_read' => 0]));
    }

    public function testMarkAllAsReadGoesOnWhenABatchIsReadMeanwhileBySomeoneElse(): void
    {
        global $DB;

        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        for ($i = 0; $i < 1005; $i++) {
            $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());
        }

        // Same connection, but the first batch is marked as read by another reader just before the update
        $racy_db = (new ReflectionClass(new class extends DB {
            public bool $read_meanwhile = false;

            public function update($table, $params, $where, array $joins = [])
            {
                if (!$this->read_meanwhile && $table === UnreadItem::getTable()) {
                    $this->read_meanwhile = true;
                    parent::update($table, $params, $where, $joins);
                }
                return parent::update($table, $params, $where, $joins);
            }
        }))->newInstanceWithoutConstructor();
        foreach ([DBmysql::class, DB::class] as $class) {
            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                if (!$property->isStatic() && $property->getDeclaringClass()->getName() === $class && $property->isInitialized($DB)) {
                    $property->setValue($racy_db, $property->getValue($DB));
                }
            }
        }

        $this->login('tech', 'tech');
        $original_db = $DB;
        $DB = $racy_db;
        try {
            UnreadItem::markAllAsRead();
        } finally {
            $DB = $original_db;
        }

        $this->assertTrue($racy_db->read_meanwhile);
        $this->assertSame(0, countElementsInTable(UnreadItem::getTable(), ['is_read' => 0]));
    }

    public function testBellControllerMarksAsReadAndUnreadAndReturnsTheCount(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        $message_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());

        $this->login('tech', 'tech');
        $controller = new BellController();
        $this->assertSame(['count' => 1], json_decode((string) $controller->count()->getContent(), true));

        // the parent has no unread item left: the lists can remove its indicator
        $this->assertSame(
            ['count' => 0, 'parent' => ['itemtype' => Ticket::class, 'items_id' => $ticket->getID()]],
            json_decode((string) $controller->read($message_id)->getContent(), true)
        );
        $this->assertTrue($this->isRead($message_id));

        $this->assertSame(['count' => 1], json_decode((string) $controller->unread($message_id)->getContent(), true));
        $this->assertFalse($this->isRead($message_id));

        $this->assertSame(['count' => 0], json_decode((string) $controller->readAll()->getContent(), true));
        $this->assertTrue($this->isRead($message_id));
    }

    public function testBellControllerKeepsTheIndicatorOfAParentStillHavingUnreadItems(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        $first_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());
        $second_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());

        $this->login('tech', 'tech');
        $controller = new BellController();
        $this->assertSame(
            ['count' => 1, 'parent' => null],
            json_decode((string) $controller->read($first_id)->getContent(), true)
        );
        $this->assertSame(
            ['count' => 0, 'parent' => ['itemtype' => Ticket::class, 'items_id' => $ticket->getID()]],
            json_decode((string) $controller->read($second_id)->getContent(), true)
        );
    }

    public static function bellWriteActionsProvider(): iterable
    {
        yield 'read' => ['read', false];
        yield 'unread' => ['unread', true];
        yield 'read all' => ['readAll', false];
    }

    #[DataProvider('bellWriteActionsProvider')]
    public function testBellControllerRejectsWritesOnAReadOnlyReplica(string $action, bool $is_read): void
    {
        global $DB;

        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        $message_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID(), $is_read);

        $this->login('tech', 'tech');
        $controller = new BellController();
        $DB->replica = true;
        try {
            // nothing is written: the browser must not display the item as changed
            $action === 'readAll' ? $controller->readAll() : $controller->$action($message_id);
            $this->fail('A write on a read-only replica must be rejected');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        } finally {
            $DB->replica = false;
        }
        $this->assertSame($is_read, $this->isRead($message_id));
    }

    public function testBellControllerReturnsTheEntriesPageByPage(): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $followup = $this->createTimelineItem(ITILFollowup::class, $ticket);
        $this->clearAllUnreadItems();
        $ids = [];
        for ($i = 0; $i < UnreadItem::BELL_PAGE_SIZE + 1; $i++) {
            $ids[] = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $followup->getID());
        }

        $this->login('tech', 'tech');
        $controller = new BellController();
        $first_page = json_decode((string) $controller->entries(new Request())->getContent(), true);
        $this->assertTrue($first_page['has_more']);
        $this->assertSame($ids[1], $first_page['last_id']);
        $this->assertSame(UnreadItem::BELL_PAGE_SIZE + 1, $first_page['count']);
        $this->assertCount(UnreadItem::BELL_PAGE_SIZE, (new Crawler($first_page['html']))->filter('[data-glpi-unread-bell-entry]'));

        $second_page = json_decode((string) $controller->entries(new Request(['before' => (string) $ids[1]]))->getContent(), true);
        $this->assertFalse($second_page['has_more']);
        $this->assertSame($ids[0], $second_page['last_id']);
        $entries = (new Crawler($second_page['html']))->filter('[data-glpi-unread-bell-entry]');
        $this->assertCount(1, $entries);
        $this->assertSame((string) $ids[0], $entries->attr('data-glpi-unread-bell-entry'));
    }

    public static function bellActionsProvider(): iterable
    {
        yield 'read' => ['read'];
        yield 'unread' => ['unread'];
    }

    #[DataProvider('bellActionsProvider')]
    public function testBellControllerRejectsAnItemTheUserCannotSee(string $action): void
    {
        $this->login();
        $ticket = $this->createTicketWithActors();
        $private_followup = $this->createPrivateItem(ITILFollowup::class, $ticket, '1');
        $this->clearAllUnreadItems();
        // an item of another user, and an item of the user that has become private
        $is_read = $action === 'unread';
        $other_id = $this->createMessage($this->getUserId('tech'), $ticket, ITILFollowup::class, $private_followup->getID(), $is_read);
        $private_id = $this->createMessage($this->getUserId('post-only'), $ticket, ITILFollowup::class, $private_followup->getID(), $is_read);

        $this->login('post-only', 'postonly');
        $controller = new BellController();
        foreach ([$other_id, $private_id] as $id) {
            try {
                $controller->$action($id);
                $this->fail("The {$action} action must be rejected");
            } catch (AccessDeniedHttpException) {
                $this->assertSame($is_read, $this->isRead($id));
            }
        }
    }

    private function clearAllUnreadItems(): void
    {
        global $DB;

        $DB->delete(UnreadItem::getTable(), [new QueryExpression('1')]);
    }

    private function renderBellEntries(): string
    {
        return TemplateRenderer::getInstance()->render('components/unread_items/bell_entries.html.twig', [
            'entries' => UnreadItem::getBellEntries(UnreadItem::getBellPage()['rows']),
        ]);
    }

    private function clearUnreadItems(CommonDBTM $parent): void
    {
        global $DB;

        $DB->delete(UnreadItem::getTable(), [
            'itemtype_parent' => $parent::class,
            'items_id_parent' => $parent->getID(),
        ]);
    }

    private function isRead(int $unread_item_id): bool
    {
        $unread_item = new UnreadItem();
        $this->assertTrue($unread_item->getFromDB($unread_item_id));

        return (bool) $unread_item->fields['is_read'];
    }

    /**
     * @param int[] $actor_types
     */
    private function setUnreadSettings(int $mode, array $actor_types): void
    {
        $this->updateItem(Entity::class, $this->getTestRootEntity(true), [
            'unread_items_mode'        => $mode,
            'unread_items_actor_types' => $actor_types,
        ], ['unread_items_actor_types']);
    }

    /**
     * Ticket, change or problem with post-only as requester, tech as technician and normal as observer.
     *
     * @param class-string<CommonITILObject> $itemtype
     */
    private function createTicketWithActors(string $itemtype = Ticket::class): CommonITILObject
    {
        return $this->createItem($itemtype, [
            'name'                => 'ITIL object with actors',
            'content'             => 'Content',
            'entities_id'         => $this->getTestRootEntity(true),
            '_users_id_requester' => $this->getUserId('post-only'),
            '_users_id_assign'    => $this->getUserId('tech'),
            '_users_id_observer'  => $this->getUserId('normal'),
        ]);
    }

    /**
     * @param class-string<CommonDBTM> $item_class
     */
    private function createPrivateItem(string $item_class, CommonITILObject $parent, string $is_private): CommonDBTM
    {
        return $this->createTimelineItem($item_class, $parent, ['is_private' => $is_private]);
    }

    /**
     * @param class-string<CommonDBTM> $item_class
     * @param array<string, mixed> $input
     */
    private function createTimelineItem(string $item_class, CommonITILObject $parent, array $input = []): CommonDBTM
    {
        $input += match ($item_class) {
            ITILFollowup::class => [
                'itemtype' => $parent::class,
                'items_id' => $parent->getID(),
                'content'  => 'Followup',
            ],
            TicketTask::class, ChangeTask::class, ProblemTask::class => [
                $parent::getForeignKeyField() => $parent->getID(),
                'content'                     => 'Task',
            ],
            Document_Item::class => [
                'documents_id' => $this->createItem(Document::class, [
                    'name'        => 'Document',
                    'entities_id' => $parent->fields['entities_id'],
                ])->getID(),
                'itemtype'     => $parent::class,
                'items_id'     => $parent->getID(),
            ],
            ITILSolution::class => [
                'itemtype' => $parent::class,
                'items_id' => $parent->getID(),
                'content'  => 'Solution',
            ],
            TicketValidation::class => [
                'tickets_id'      => $parent->getID(),
                'itemtype_target' => User::class,
                'items_id_target' => Session::getLoginUserID(),
            ],
        };

        return $this->createItem($item_class, $input);
    }

    /**
     * Ids of the unread items returned to the current user.
     *
     * @return int[]
     */
    private function getVisibleUnreadIds(): array
    {
        global $DB;

        $iterator = $DB->request(['SELECT' => UnreadItem::getTableField('id')] + UnreadItem::getVisibleCriteria());

        return array_map('intval', array_column(iterator_to_array($iterator, false), 'id'));
    }

    private function getUserId(string $name): int
    {
        return getItemByTypeName(User::class, $name, true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getUnreadItems(CommonDBTM $item): array
    {
        return (new UnreadItem())->find(['itemtype' => $item::class, 'items_id' => $item->getID()]);
    }

    /**
     * @return array{Ticket, ITILFollowup}
     */
    private function createTicketWithFollowup(): array
    {
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket with unread messages',
            'content'     => 'Content',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Followup',
        ]);

        return [$ticket, $followup];
    }

    /**
     * Insert the message directly in DB, to control its user, read state and date.
     */
    private function createMessage(
        int $users_id,
        CommonDBTM $parent,
        string $itemtype,
        int $items_id,
        bool $is_read = false,
        int $months_ago = 0,
    ): int {
        global $DB;

        $DB->insert(UnreadItem::getTable(), [
            'users_id'        => $users_id,
            'itemtype_parent' => $parent::class,
            'items_id_parent' => $parent->getID(),
            'itemtype'        => $itemtype,
            'items_id'        => $items_id,
            'date'            => date('Y-m-d H:i:s', strtotime("-{$months_ago} months")),
            'is_read'         => (int) $is_read,
        ]);

        return $DB->insertId();
    }
}
