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

namespace tests\units\Glpi\Form\Destination;

use Glpi\Form\Destination\CommonITILField\AssigneeField;
use Glpi\Form\Destination\CommonITILField\AssigneeFieldConfig;
use Glpi\Form\Destination\CommonITILField\ITILActorFieldStrategy;
use Glpi\Form\Destination\CommonITILField\RequesterField;
use Glpi\Form\Destination\CommonITILField\RequesterFieldConfig;
use Glpi\Form\Destination\FormDestinationTicket;
use Glpi\Form\Form;
use Glpi\Form\QuestionType\QuestionTypeShortText;
use Glpi\Tests\Form\Destination\AbstractCommonITILFormDestinationType;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use Group;
use Item_Ticket;
use Notification;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use QueuedNotification;
use Ticket;
use User;

class FormDestinationTicketTest extends AbstractCommonITILFormDestinationType
{
    use FormTesterTrait;

    #[Override]
    protected function getTestedInstance(): FormDestinationTicket
    {
        return new FormDestinationTicket();
    }

    public static function formatConfigInputNameProvider(): iterable
    {
        yield 'Simple field' => [
            'field_key' => 'title',
            'expected'  => 'config[title]',
        ];
        yield 'Array field' => [
            'field_key' => 'my_values[]',
            'expected'  => 'config[my_values][]',
        ];
    }

    #[DataProvider('formatConfigInputNameProvider')]
    public function testFormatConfigInputName(
        string $field_key,
        string $expected
    ): void {
        $input_name = $this->getTestedInstance()->formatConfigInputName(
            $field_key,
        );
        $this->assertEquals($expected, $input_name);
    }

    public function testNoDuplicatedUpdateNotificationOnCreation(): void
    {
        global $CFG_GLPI, $DB;

        $this->login();
        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;
        $this->updateItem(Notification::class, getItemByTypeName(Notification::class, 'Update Ticket', true), [
            'is_active' => 1,
        ]);

        $user_id = getItemByTypeName(User::class, TU_USER, true);
        $group = $this->createItem(Group::class, ['name' => __FUNCTION__, 'entities_id' => $this->getTestRootEntity(true)]);

        // The group assignment moves the ticket to "Processing (assigned)",
        // which sends one "update" notification.
        $builder = new FormBuilder(__FUNCTION__);
        $builder->setShouldInitDestinations(false);
        $builder->addQuestion("Name", QuestionTypeShortText::class);
        $builder->addDestination(FormDestinationTicket::class, 'Ticket', [
            RequesterField::getKey() => (new RequesterFieldConfig(
                strategies: [ITILActorFieldStrategy::SPECIFIC_VALUES],
                specific_itilactors_ids: [User::getForeignKeyField() . '-' . $user_id],
            ))->jsonSerialize(),
            AssigneeField::getKey() => (new AssigneeFieldConfig(
                strategies: [ITILActorFieldStrategy::SPECIFIC_VALUES],
                specific_itilactors_ids: [Group::getForeignKeyField() . '-' . $group->getID()],
            ))->jsonSerialize(),
        ]);
        $form = $this->createForm($builder);

        $ticket = $this->sendFormAndGetCreatedTicket($form, ["Name" => "My name"]);

        // The form is still linked to the ticket
        $this->assertEquals(1, countElementsInTable(Item_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
            'itemtype'   => Form::class,
            'items_id'   => $form->getID(),
        ]));

        // Linking the form must not send another "update" notification
        $notifications = $DB->request([
            'SELECT'  => ['recipient', 'COUNT' => '* AS cpt'],
            'FROM'    => QueuedNotification::getTable(),
            'WHERE'   => [
                'itemtype' => Ticket::class,
                'items_id' => $ticket->getID(),
                'event'    => 'update',
            ],
            'GROUPBY' => 'recipient',
        ]);
        $this->assertGreaterThan(0, count($notifications));
        foreach ($notifications as $notification) {
            $this->assertEquals(1, $notification['cpt'], $notification['recipient']);
        }
    }
}
