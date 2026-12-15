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

use CommonDBRelation;
use CommonDBVisible;
use Entity;
use Entity_KnowbaseItem;
use Entity_Reminder;
use Entity_RSSFeed;
use Glpi\Tests\DbTestCase;
use Group;
use Group_KnowbaseItem;
use Group_Reminder;
use Group_RSSFeed;
use KnowbaseItem;
use KnowbaseItem_Profile;
use KnowbaseItem_User;
use PHPUnit\Framework\Attributes\DataProvider;
use Profile;
use Profile_Reminder;
use Profile_RSSFeed;
use Reminder;
use Reminder_User;
use RSSFeed;
use RSSFeed_User;
use Session;
use User;

final class CommonDBVisibleTest extends DbTestCase
{
    /**
     * @return iterable<array{class-string<CommonDBVisible>, string, class-string<CommonDBRelation>|null}>
     */
    public static function getVisibilityTargetClassProvider(): iterable
    {
        yield [Reminder::class, User::class, Reminder_User::class];
        yield [Reminder::class, Group::class, Group_Reminder::class];
        yield [Reminder::class, Profile::class, Profile_Reminder::class];
        yield [Reminder::class, Entity::class, Entity_Reminder::class];
        yield [Reminder::class, 'InvalidType', null];

        yield [RSSFeed::class, User::class, RSSFeed_User::class];
        yield [RSSFeed::class, Group::class, Group_RSSFeed::class];
        yield [RSSFeed::class, Profile::class, Profile_RSSFeed::class];
        yield [RSSFeed::class, Entity::class, Entity_RSSFeed::class];
        yield [RSSFeed::class, 'InvalidType', null];

        yield [KnowbaseItem::class, User::class, KnowbaseItem_User::class];
        yield [KnowbaseItem::class, Group::class, Group_KnowbaseItem::class];
        yield [KnowbaseItem::class, Profile::class, KnowbaseItem_Profile::class];
        yield [KnowbaseItem::class, Entity::class, Entity_KnowbaseItem::class];
        yield [KnowbaseItem::class, 'InvalidType', null];

        yield [CommonDBVisible::class, User::class, null];
        yield [CommonDBVisible::class, Group::class, null];
    }

    /**
     * @param class-string<CommonDBVisible> $visible_class
     */
    #[DataProvider('getVisibilityTargetClassProvider')]
    public function testGetVisibilityTargetClass(string $visible_class, string $target_type, ?string $expected): void
    {
        $this->assertSame($expected, $visible_class::getVisibilityTargetClass($target_type));
    }

    /**
     * @return iterable<string, array{input: array<string, mixed>, type: string|null, expected: array<string, mixed>|null}>
     */
    public static function prepareVisibilityTargetInputProvider(): iterable
    {
        yield 'Entity -1 (int) rejected' => [
            'input' => ['_type' => Entity::class, 'entities_id' => -1],
            'type' => null,
            'expected' => null,
        ];
        yield 'Entity -1 (string) rejected' => [
            'input' => ['_type' => Entity::class, 'entities_id' => '-1'],
            'type' => null,
            'expected' => null,
        ];
        yield 'Entity empty string rejected' => [
            'input' => ['_type' => Entity::class, 'entities_id' => ''],
            'type' => null,
            'expected' => null,
        ];
        yield 'Entity -0.5 (string) rejected' => [
            'input' => ['_type' => Entity::class, 'entities_id' => '-0.5'],
            'type' => null,
            'expected' => null,
        ];
        yield 'Entity 0.5 (string) rejected' => [
            'input' => ['_type' => Entity::class, 'entities_id' => '0.5'],
            'type' => null,
            'expected' => null,
        ];

        yield 'Entity 0 (int) kept' => [
            'input' => ['_type' => Entity::class, 'entities_id' => 0, 'is_recursive' => 1],
            'type' => null,
            'expected' => ['_type' => Entity::class, 'entities_id' => 0, 'is_recursive' => 1],
        ];
        yield 'Entity 0 (string) kept' => [
            'input' => ['_type' => Entity::class, 'entities_id' => '0', 'is_recursive' => '0'],
            'type' => null,
            'expected' => ['_type' => Entity::class, 'entities_id' => '0', 'is_recursive' => '0'],
        ];

        yield 'Group with entity -1 (int) turned into no restriction' => [
            'input' => ['_type' => Group::class, 'groups_id' => 3, 'entities_id' => -1],
            'type' => null,
            'expected' => ['_type' => Group::class, 'groups_id' => 3, 'entities_id' => 'NULL', 'no_entity_restriction' => 1],
        ];
        yield 'Group with entity -1 (string) turned into no restriction' => [
            'input' => ['_type' => Group::class, 'groups_id' => '3', 'entities_id' => '-1'],
            'type' => null,
            'expected' => ['_type' => Group::class, 'groups_id' => '3', 'entities_id' => 'NULL', 'no_entity_restriction' => 1],
        ];

        yield 'Profile with entity -1 (int) turned into no restriction' => [
            'input' => ['_type' => Profile::class, 'profiles_id' => 4, 'entities_id' => -1],
            'type' => null,
            'expected' => ['_type' => Profile::class, 'profiles_id' => 4, 'entities_id' => 'NULL', 'no_entity_restriction' => 1],
        ];
        yield 'Profile with entity -1 (string) turned into no restriction' => [
            'input' => ['_type' => Profile::class, 'profiles_id' => '4', 'entities_id' => '-1'],
            'type' => null,
            'expected' => ['_type' => Profile::class, 'profiles_id' => '4', 'entities_id' => 'NULL', 'no_entity_restriction' => 1],
        ];

        yield 'Group with explicit entity kept without no_entity_restriction' => [
            'input' => ['_type' => Group::class, 'groups_id' => 3, 'entities_id' => 0],
            'type' => null,
            'expected' => ['_type' => Group::class, 'groups_id' => 3, 'entities_id' => 0],
        ];
        yield 'Profile with explicit entity kept without no_entity_restriction' => [
            'input' => ['_type' => Profile::class, 'profiles_id' => 4, 'entities_id' => 2],
            'type' => null,
            'expected' => ['_type' => Profile::class, 'profiles_id' => 4, 'entities_id' => 2],
        ];
        yield 'Group with entity -1.5 (string) not turned into no restriction' => [
            'input' => ['_type' => Group::class, 'groups_id' => 3, 'entities_id' => '-1.5'],
            'type' => null,
            'expected' => ['_type' => Group::class, 'groups_id' => 3, 'entities_id' => '-1.5'],
        ];
        yield 'Profile with entity -1.5 (string) not turned into no restriction' => [
            'input' => ['_type' => Profile::class, 'profiles_id' => 4, 'entities_id' => '-1.5'],
            'type' => null,
            'expected' => ['_type' => Profile::class, 'profiles_id' => 4, 'entities_id' => '-1.5'],
        ];

        yield 'User with empty string users_id rejected' => [
            'input' => ['_type' => User::class, 'users_id' => ''],
            'type' => null,
            'expected' => null,
        ];
        yield 'User with zero users_id rejected' => [
            'input' => ['_type' => User::class, 'users_id' => 0],
            'type' => null,
            'expected' => null,
        ];
        yield 'User with missing users_id rejected' => [
            'input' => ['_type' => User::class],
            'type' => null,
            'expected' => null,
        ];
        yield 'User with valid users_id kept' => [
            'input' => ['_type' => User::class, 'users_id' => 2],
            'type' => null,
            'expected' => ['_type' => User::class, 'users_id' => 2],
        ];

        yield 'Group with empty/zero groups_id rejected' => [
            'input' => ['_type' => Group::class, 'groups_id' => 0, 'entities_id' => -1],
            'type' => null,
            'expected' => null,
        ];
        yield 'Profile with empty profiles_id rejected' => [
            'input' => ['_type' => Profile::class, 'profiles_id' => '', 'entities_id' => -1],
            'type' => null,
            'expected' => null,
        ];
        yield 'Invalid _type rejected' => [
            'input' => ['_type' => 'InvalidType', 'users_id' => 2],
            'type' => null,
            'expected' => null,
        ];
        yield 'Empty input rejected' => [
            'input' => [],
            'type' => null,
            'expected' => null,
        ];

        yield 'Explicit type without _type accepted for User' => [
            'input' => ['users_id' => 2],
            'type' => User::class,
            'expected' => ['users_id' => 2],
        ];
        yield 'Explicit type without _type normalizes Group -1 entity' => [
            'input' => ['groups_id' => 3, 'entities_id' => -1],
            'type' => Group::class,
            'expected' => ['groups_id' => 3, 'entities_id' => 'NULL', 'no_entity_restriction' => 1],
        ];
        yield 'Explicit type without _type rejects Entity -1' => [
            'input' => ['entities_id' => -1],
            'type' => Entity::class,
            'expected' => null,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('prepareVisibilityTargetInputProvider')]
    public function testPrepareVisibilityTargetInput(array $input, ?string $type, ?array $expected): void
    {
        $this->assertSame($expected, CommonDBVisible::prepareVisibilityTargetInput($input, $type));
    }

    public function testVisibilityRelationAddEnforcesValidationAndNormalization(): void
    {
        $this->login();
        $user_id = Session::getLoginUserID();

        $group = $this->createItem(Group::class, ['name' => 'Visibility target test group']);
        $profile_id = getItemByTypeName(Profile::class, 'Admin', true);

        $reminder = $this->createItem(Reminder::class, [
            'name'     => 'Visibility relation reminder',
            'text'     => 'Content',
            'users_id' => $user_id,
        ]);

        $this->assertFalse((new Entity_Reminder())->add([
            'reminders_id' => $reminder->getID(),
            'entities_id'  => -1,
        ]));
        $this->assertFalse((new Reminder_User())->add([
            'reminders_id' => $reminder->getID(),
            'users_id'     => 0,
        ]));

        $group_reminder = new Group_Reminder();
        $group_reminder_id = $group_reminder->add([
            'reminders_id' => $reminder->getID(),
            'groups_id'    => $group->getID(),
            'entities_id'  => -1,
        ]);
        $this->assertGreaterThan(0, (int) $group_reminder_id);
        $this->assertTrue($group_reminder->getFromDB((int) $group_reminder_id));
        $this->assertNull($group_reminder->fields['entities_id']);
        $this->assertSame(1, $group_reminder->fields['no_entity_restriction']);

        $rssfeed = $this->createItem(RSSFeed::class, [
            'name'      => 'Visibility relation RSS feed',
            'url'       => 'https://glpi-project.org/feed',
            'users_id'  => $user_id,
            'is_active' => 1,
        ]);
        $profile_rssfeed = new Profile_RSSFeed();
        $profile_rssfeed_id = $profile_rssfeed->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'profiles_id' => $profile_id,
            'entities_id' => -1,
        ]);
        $this->assertGreaterThan(0, (int) $profile_rssfeed_id);
        $this->assertTrue($profile_rssfeed->getFromDB((int) $profile_rssfeed_id));
        $this->assertNull($profile_rssfeed->fields['entities_id']);
        $this->assertSame(1, $profile_rssfeed->fields['no_entity_restriction']);

        $kb = $this->createItem(KnowbaseItem::class, [
            'name'     => 'Visibility relation KB',
            'answer'   => 'Answer',
            'users_id' => $user_id,
        ]);
        $this->assertFalse((new Entity_KnowbaseItem())->add([
            'knowbaseitems_id' => $kb->getID(),
            'entities_id'      => -1,
        ]));

        $group_kb = new Group_KnowbaseItem();
        $group_kb_id = $group_kb->add([
            'knowbaseitems_id' => $kb->getID(),
            'groups_id'        => $group->getID(),
            'entities_id'      => -1,
        ]);
        $this->assertGreaterThan(0, (int) $group_kb_id);
        $this->assertTrue($group_kb->getFromDB((int) $group_kb_id));
        $this->assertNull($group_kb->fields['entities_id']);
        $this->assertSame(1, $group_kb->fields['no_entity_restriction']);

        // Duplicate unrestricted group target must still be rejected
        $this->assertFalse((new Group_KnowbaseItem())->add([
            'knowbaseitems_id' => $kb->getID(),
            'groups_id'        => $group->getID(),
            'entities_id'      => -1,
        ]));
        $this->hasSessionMessages(ERROR, ['This target already exists for this article.']);
    }
}
