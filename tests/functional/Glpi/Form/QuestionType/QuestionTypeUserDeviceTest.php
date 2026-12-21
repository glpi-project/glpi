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

namespace tests\units\Glpi\Form\QuestionType;

use Computer;
use Entity;
use Glpi\Form\AnswersHandler\AnswersHandler;
use Glpi\Form\AnswersSet;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\QuestionTypeUserDevice;
use Glpi\Form\QuestionType\QuestionTypeUserDevicesConfig;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use Session;
use Ticket;
use User;

use function Safe\json_encode;

final class QuestionTypeUserDeviceTest extends DbTestCase
{
    use FormTesterTrait;

    public function testUserDeviceAnswerIsDisplayedInTicketDescription(): void
    {
        $this->login();
        $computer = $this->createItem(Computer::class, [
            'name' => 'My computer',
            'entities_id' => Session::getActiveEntity(),
            'users_id' => Session::getLoginUserID(),
        ]);

        $builder = new FormBuilder();
        $builder->addQuestion("Computer", QuestionTypeUserDevice::class);
        $form = $this->createForm($builder);

        $ticket = $this->sendFormAndGetCreatedTicket($form, [
            "Computer" => Computer::class . '_' . $computer->getID(),
        ]);

        $this->assertStringContainsString(
            "1) Computer: My computer",
            strip_tags($ticket->fields['content']),
        );
    }

    public function testMandatoryValidationAcceptsNamespacedDeviceKey(): void
    {
        $this->login();

        $definition = $this->initAssetDefinition();
        $asset_class = $definition->getAssetClassName();
        // The asset must be allowed for the helpdesk to be offered as a user device
        $_SESSION['glpiactiveprofile']['helpdesk_item_type'][] = $asset_class;
        $asset = $this->createItem($asset_class, [
            'name'       => 'My custom asset',
            'entities_id' => Session::getActiveEntity(),
            'users_id'   => Session::getLoginUserID(),
        ]);

        $builder = new FormBuilder();
        $builder->addQuestion("Device", QuestionTypeUserDevice::class, is_mandatory: true);
        $form = $this->createForm($builder);

        $question_id = $this->getQuestionId($form, "Device");

        $result = AnswersHandler::getInstance()->validateAnswers(
            $form,
            [$question_id => $asset_class . '_' . $asset->getID()]
        );

        $this->assertTrue($result->isValid());
    }

    public function testOwnDeviceIsLinkedToTicket(): void
    {
        $this->login();
        $computer = $this->createItem(Computer::class, [
            'name'        => 'My computer',
            'entities_id' => $this->getTestRootEntity(true),
            'users_id'    => Session::getLoginUserID(),
        ]);

        $form = $this->createFormWithUserDeviceQuestion();
        $answers_set = $this->sendFormAndGetAnswerSet($form, [
            "Device" => Computer::class . '_' . $computer->getID(),
        ]);

        $this->assertEquals(
            [['itemtype' => Computer::class, 'items_id' => $computer->getID()]],
            $this->getUserDeviceRawAnswer($form, $answers_set),
        );
        $this->assertEquals(
            [$computer->getID() => $computer->getID()],
            $this->getCreatedTicket($answers_set)->getLinkedItems()[Computer::class] ?? [],
        );
    }

    public function testDeviceOfAnotherUserIsRejected(): void
    {
        $this->login();
        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer of another user',
            'entities_id' => $this->getTestRootEntity(true),
            'serial'      => 'SERIAL-OTHER-USER',
            'users_id'    => getItemByTypeName(User::class, 'tech', true),
        ]);

        $this->assertDeviceIsRejected(Computer::class . '_' . $computer->getID(), 'Computer of another user');
    }

    public function testOwnDeviceOutsideActiveEntitiesIsRejected(): void
    {
        $this->login();
        $computer = $this->createItem(Computer::class, [
            'name'        => 'My computer in another entity',
            'entities_id' => getItemByTypeName(Entity::class, '_test_child_1', true),
            'users_id'    => Session::getLoginUserID(),
        ]);
        $this->setEntity('_test_root_entity', false);

        $this->assertDeviceIsRejected(
            Computer::class . '_' . $computer->getID(),
            'My computer in another entity'
        );
    }

    public function testItemThatIsNotADeviceIsRejected(): void
    {
        $this->login();
        $user = getItemByTypeName(User::class, 'tech');

        $this->assertDeviceIsRejected(User::class . '_' . $user->getID(), $user->getName());
    }

    public function testFormatRawAnswerIgnoresItemsThatAreNotDevices(): void
    {
        $this->login();
        $computer = $this->createItem(Computer::class, [
            'name'        => 'My computer',
            'entities_id' => $this->getTestRootEntity(true),
            'users_id'    => Session::getLoginUserID(),
        ]);
        $user = getItemByTypeName(User::class, 'tech');

        $form = $this->createFormWithUserDeviceQuestion();
        $question = Question::getById($this->getQuestionId($form, "Device"));

        $this->assertEquals(
            'My computer',
            (new QuestionTypeUserDevice())->formatRawAnswer([
                ['itemtype' => User::class, 'items_id' => $user->getID()],
                ['itemtype' => Computer::class, 'items_id' => $computer->getID()],
            ], $question),
        );
    }

    public function testValidationRejectsDeviceOfAnotherUser(): void
    {
        $this->login();
        $own_computer = $this->createItem(Computer::class, [
            'name'        => 'My computer',
            'entities_id' => $this->getTestRootEntity(true),
            'users_id'    => Session::getLoginUserID(),
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'Computer of another user',
            'entities_id' => $this->getTestRootEntity(true),
            'users_id'    => getItemByTypeName(User::class, 'tech', true),
        ]);

        foreach ([true, false] as $is_mandatory) {
            $builder = new FormBuilder();
            $builder->addQuestion("Device", QuestionTypeUserDevice::class, is_mandatory: $is_mandatory);
            $form = $this->createForm($builder);
            $question_id = $this->getQuestionId($form, "Device");
            $handler = AnswersHandler::getInstance();

            $this->assertTrue($handler->validateAnswers($form, [
                $question_id => Computer::class . '_' . $own_computer->getID(),
            ])->isValid());
            $this->assertFalse($handler->validateAnswers($form, [
                $question_id => Computer::class . '_' . $other_computer->getID(),
            ])->isValid());
            $this->assertFalse($handler->validateAnswers($form, [
                $question_id => [
                    Computer::class . '_' . $own_computer->getID(),
                    Computer::class . '_' . $other_computer->getID(),
                ],
            ])->isValid());
        }
    }

    public function testConditionValueIgnoresDeviceOfAnotherUser(): void
    {
        $this->login();
        $own_computer = $this->createItem(Computer::class, [
            'name'        => 'My computer',
            'entities_id' => $this->getTestRootEntity(true),
            'users_id'    => Session::getLoginUserID(),
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'Computer of another user',
            'entities_id' => $this->getTestRootEntity(true),
            'users_id'    => getItemByTypeName(User::class, 'tech', true),
        ]);
        $user = getItemByTypeName(User::class, 'tech');

        $this->assertEquals(
            ['My computer'],
            (new QuestionTypeUserDevice())->transformConditionValueForComparisons([
                Computer::class . '_' . $own_computer->getID(),
                Computer::class . '_' . $other_computer->getID(),
                User::class . '_' . $user->getID(),
                [Computer::class, $other_computer->getID()],
            ], new QuestionTypeUserDevicesConfig(true)),
        );
    }

    private function assertDeviceIsRejected(string $device, string $device_name): void
    {
        $form = $this->createFormWithUserDeviceQuestion();
        $answers_set = $this->sendFormAndGetAnswerSet($form, [
            "Device" => [$device],
        ]);

        // The device is not stored in the answers
        $this->assertEquals([], $this->getUserDeviceRawAnswer($form, $answers_set));

        // The device is neither linked to the ticket nor displayed in its content
        $ticket = $this->getCreatedTicket($answers_set);
        $linked_items = $ticket->getLinkedItems();
        unset($linked_items[Form::class]);
        $this->assertEquals([], $linked_items);
        $this->assertStringNotContainsString($device_name, $ticket->fields['content']);
    }

    private function createFormWithUserDeviceQuestion(): Form
    {
        $builder = new FormBuilder();
        $builder->addQuestion("Device", QuestionTypeUserDevice::class, extra_data: json_encode([
            'is_multiple_devices' => true,
        ]));

        return $this->createForm($builder);
    }

    private function getUserDeviceRawAnswer(Form $form, AnswersSet $answers_set): mixed
    {
        return $answers_set
            ->getAnswerByQuestionId($this->getQuestionId($form, "Device"))
            ?->getRawAnswer();
    }

    private function getCreatedTicket(AnswersSet $answers_set): Ticket
    {
        $created_items = $answers_set->getCreatedItems();
        $this->assertCount(1, $created_items);

        $ticket = current($created_items);
        $this->assertInstanceOf(Ticket::class, $ticket);

        return $ticket;
    }
}
