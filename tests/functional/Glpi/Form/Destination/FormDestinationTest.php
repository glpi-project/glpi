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

use CommonGLPI;
use DBmysql;
use Entity;
use Glpi\Controller\Form\Destination\AddDestinationController;
use Glpi\Controller\Form\Destination\UpdateDestinationController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Form\Condition\CreationStrategy;
use Glpi\Form\Condition\LogicOperator;
use Glpi\Form\Condition\Type;
use Glpi\Form\Condition\ValueOperator;
use Glpi\Form\Destination\FormDestination;
use Glpi\Form\Destination\FormDestinationTicket;
use Glpi\Form\Form;
use Glpi\Form\QuestionType\QuestionTypeRadio;
use Glpi\Form\QuestionType\QuestionTypeSelectableExtraDataConfig;
use Glpi\Form\QuestionType\QuestionTypeShortText;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use Symfony\Component\HttpFoundation\Request;

final class FormDestinationTest extends DbTestCase
{
    use FormTesterTrait;

    public function testGetTabNameForFormWithDestinations()
    {
        $this->login();

        $_SESSION['glpishow_count_on_tabs'] = true;
        $form = $this->createAndGetFormWithFourDestinations();

        // 5 because 4 specific + 1 mandatory destination
        $this->checkGetTabNameForItem($form, "Destinations 5");
    }

    public function testGetTabNameForFormWithDestinationsWithoutCount()
    {
        $this->login();

        $_SESSION['glpishow_count_on_tabs'] = false;
        $form = $this->createAndGetFormWithFourDestinations();

        $this->checkGetTabNameForItem($form, "Destinations");
    }

    private function checkGetTabNameForItem(
        CommonGLPI $item,
        string $expected_tab_name
    ): void {
        $link = new FormDestination();
        $tab_name = $link->getTabNameForItem($item);

        // Strip tags to keep only the relevant data
        $tab_name = strip_tags($tab_name);

        $this->assertEquals($expected_tab_name, $tab_name);
    }

    /**
     * Test the displayTabContentForItem method
     *
     * The HTML content itselft is not tested, as it should be handled by an
     * E2E test instead.
     */
    public function testDisplayTabContentForItem(): void
    {
        $link = new FormDestination();
        $form = $this->createAndGetFormWithFourDestinations();

        // Render tab content
        ob_start();
        $return = $link->displayTabContentForItem($form);
        ob_end_clean();

        $this->assertTrue($return);
    }

    public function testDisplayTabContentForItemWithNotExistingItemType(): void
    {
        $link = new FormDestination();
        $form = $this->createAndGetFormWithFourDestinations();

        $destination = $this->createItem(FormDestination::class, [
            'forms_forms_id' => $form->getID(),
            'itemtype'       => FormDestinationTicket::class,
            'name'           => 'Plugin not existing',
        ], ['config']);

        /** @var DBmysql $DB */
        global $DB;

        // We force the itemtype to be not existing, we use $DB->update to avoid itemtype checking that will deny it
        $DB->update(FormDestination::getTable(), [
            'itemtype' => 'GlpiPlugin\NotExistingPlugin\Form\ComputerDestination',
        ], ['id' => $destination->getID()]);

        $destination->getFromDB($destination->getID());
        $this->assertEquals('GlpiPlugin\NotExistingPlugin\Form\ComputerDestination', $destination->fields['itemtype']);

        // Render tab content
        ob_start();
        $return = $link->displayTabContentForItem($form);
        ob_end_clean();

        $this->assertTrue($return);
    }

    public function testWarningsAreRendereredInTabContent()
    {
        // Arrange: create a form and remove its default destination
        $form = $this->createForm(new FormBuilder());
        $destinations = $form->getDestinations();
        foreach ($destinations as $destination) {
            $this->deleteItem($destination::class, $destination->getId(), true);
        }

        // Act: display the destination tab
        $destination = new FormDestination();
        ob_start();
        $destination->displayTabContentForItem($form);
        $content = ob_get_clean();

        // Assert: the content should contain the warning
        $this->assertStringContainsString(
            "This form is invalid, it must create at least one item.",
            $content
        );
    }

    public function testConditionsDataAreCleanedWhenStrategyIsReset(): void
    {
        // Arrange: create a form with creation conditions on a destination
        $builder = new FormBuilder();
        $builder->addQuestion("My question", QuestionTypeShortText::class);
        $builder->setDestinationCondition("Ticket", CreationStrategy::CREATED_IF, [
            [
                'logic_operator' => LogicOperator::AND,
                'item_name'      => "My question",
                'item_type'      => Type::QUESTION,
                'value_operator' => ValueOperator::EQUALS,
                'value'          => "Yes",
            ],
        ]);
        $form = $this->createForm($builder);

        // Act: reset the destiantion's creation strategy
        $destination_id = $this->getDestinationId($form, "Ticket");
        $destination = $this->updateItem(FormDestination::class, $destination_id, [
            'creation_strategy' => CreationStrategy::ALWAYS_CREATED->value,
        ]);

        // Assert: the conditions should be deleted
        $this->assertEmpty($destination->getConfiguredConditionsData());
    }

    public function testScientificNotationInConditon(): void
    {
        // Arrange: create a form with a very specific condition
        $builder = new FormBuilder();
        $builder->addQuestion(
            name: "Radio",
            type: QuestionTypeRadio::class,
            extra_data: json_encode(
                new QuestionTypeSelectableExtraDataConfig(
                    [
                        '646012933e9268' => 'Option 1',
                    ],
                )
            )
        );
        $builder->setDestinationCondition(
            "Ticket",
            CreationStrategy::CREATED_IF,
            [
                [
                    'logic_operator' => LogicOperator::AND,
                    'item_name'      => "Radio",
                    'item_type'      => Type::QUESTION,
                    'value_operator' => ValueOperator::EQUALS,
                    'value'          => "646012933e9268",
                ],
            ],
        );
        $form = $this->createForm($builder);

        // Act: get the configured conditions
        $destination = current($form->getDestinations());
        $conditions = $destination->getConfiguredConditionsData();

        // Assert: make sure the radio id was not cast to infinity
        $this->assertNotEquals(INF, $conditions[0]->getValue());
    }

    public function testCannotMoveDestinationToFormInAnotherEntity(): void
    {
        [$own_form, $foreign_form] = $this->createOwnAndForeignForms();
        $id = $this->getDestinationId($own_form, "Ticket");

        // Updating the destination on its own form still works
        $this->updateItem(FormDestination::class, $id, [
            'forms_forms_id' => $own_form->getID(),
            'name'           => 'Updated name',
        ]);

        // Moving the destination to a form of another entity is refused
        $destination = new FormDestination();
        $this->assertFalse($destination->update([
            'id'             => $id,
            'forms_forms_id' => $foreign_form->getID(),
        ]));
        $this->hasSessionMessages(INFO, [
            sprintf('Cannot update item Destinations #%d: not enough right on the parent(s) item(s)', $id),
        ]);

        $this->assertTrue($destination->getFromDB($id));
        $this->assertSame($own_form->getID(), $destination->fields['forms_forms_id']);
    }

    public function testUpdateControllerUpdatesDestinationOfForm(): void
    {
        [$own_form] = $this->createOwnAndForeignForms();
        $id = $this->getDestinationId($own_form, "Ticket");

        $request = Request::create('', 'POST', ['name' => 'Updated name']);
        (new UpdateDestinationController())($request, $own_form->getID(), $id);

        $destination = FormDestination::getById($id);
        $this->assertInstanceOf(FormDestination::class, $destination);
        $this->assertSame('Updated name', $destination->fields['name']);
        $this->assertSame($own_form->getID(), $destination->fields['forms_forms_id']);
    }

    public function testUpdateControllerRefusesDestinationOfAnotherForm(): void
    {
        [$own_form, $foreign_form] = $this->createOwnAndForeignForms();
        $id = $this->getDestinationId($own_form, "Ticket");
        $foreign_id = $this->getDestinationId($foreign_form, "Ticket");

        $request = Request::create('', 'POST', ['name' => 'Updated name']);

        try {
            (new UpdateDestinationController())($request, $foreign_form->getID(), $id);
            $this->fail('Expected AccessDeniedHttpException for foreign form URL');
        } catch (AccessDeniedHttpException) {
            // Expected
        }

        $own_destination = FormDestination::getById($id);
        $this->assertInstanceOf(FormDestination::class, $own_destination);
        $this->assertSame('Ticket', $own_destination->fields['name']);

        // Reverse direction: authorized form URL with a destination belonging to another form
        try {
            (new UpdateDestinationController())($request, $own_form->getID(), $foreign_id);
            $this->fail('Expected NotFoundHttpException for foreign destination ID');
        } catch (NotFoundHttpException) {
            // Expected
        }

        $foreign_destination = FormDestination::getById($foreign_id);
        $this->assertInstanceOf(FormDestination::class, $foreign_destination);
        $this->assertSame('Ticket', $foreign_destination->fields['name']);
    }

    public function testAddControllerRefusesToDuplicateNonexistentDestination(): void
    {
        [$own_form] = $this->createOwnAndForeignForms();
        $before = countElementsInTable(FormDestination::getTable(), [
            'forms_forms_id' => $own_form->getID(),
        ]);

        $request = Request::create('', 'POST', ['id' => 999999]);
        try {
            (new AddDestinationController())($request, $own_form->getID());
            $this->fail('Expected NotFoundHttpException for nonexistent destination');
        } catch (NotFoundHttpException) {
            // Expected
        }

        $this->assertSame($before, countElementsInTable(FormDestination::getTable(), [
            'forms_forms_id' => $own_form->getID(),
        ]));
    }

    public function testAddControllerDuplicatesDestinationOfForm(): void
    {
        [$own_form] = $this->createOwnAndForeignForms();
        $id = $this->getDestinationId($own_form, "Ticket");

        $request = Request::create('', 'POST', ['id' => $id]);
        (new AddDestinationController())($request, $own_form->getID());

        $this->assertSame(2, countElementsInTable(FormDestination::getTable(), [
            'forms_forms_id' => $own_form->getID(),
            'name'           => 'Ticket',
        ]));
    }

    public function testAddControllerRefusesToDuplicateDestinationOfAnotherForm(): void
    {
        [$own_form, $foreign_form] = $this->createOwnAndForeignForms();
        $foreign_id = $this->getDestinationId($foreign_form, "Ticket");

        $request = Request::create('', 'POST', ['id' => $foreign_id]);

        $this->expectException(NotFoundHttpException::class);
        (new AddDestinationController())($request, $own_form->getID());
    }

    /**
     * Create two forms in sibling entities, then restrict the session to the
     * entity of the first one.
     *
     * @return array{Form, Form}
     */
    private function createOwnAndForeignForms(): array
    {
        $this->login();

        $own_form = $this->createForm(
            (new FormBuilder("Own form"))
                ->setEntitiesId(getItemByTypeName(Entity::class, '_test_child_1', true))
        );
        $foreign_form = $this->createForm(
            (new FormBuilder("Foreign form"))
                ->setEntitiesId(getItemByTypeName(Entity::class, '_test_child_2', true))
        );

        $this->setEntity('_test_child_1', false);

        return [$own_form, $foreign_form];
    }

    private function createAndGetFormWithFourDestinations(): Form
    {
        $builder = new FormBuilder();
        $builder->addQuestion("Name", QuestionTypeShortText::class)
            ->addDestination(FormDestinationTicket::class, 'destination 1')
            ->addDestination(FormDestinationTicket::class, 'destination 2')
            ->addDestination(FormDestinationTicket::class, 'destination 3')
            ->addDestination(FormDestinationTicket::class, 'destination 4')
        ;
        return $this->createForm($builder);
    }
}
