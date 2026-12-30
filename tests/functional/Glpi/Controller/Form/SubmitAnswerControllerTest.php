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

namespace tests\units\Glpi\Controller\Form;

use CommonITILActor;
use Entity;
use Glpi\Altcha\AltchaManager;
use Glpi\Controller\Form\SubmitAnswerController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Form\AccessControl\ControlType\DirectAccess;
use Glpi\Form\AccessControl\ControlType\DirectAccessConfig;
use Glpi\Form\Condition\CreationStrategy;
use Glpi\Form\Condition\LogicOperator;
use Glpi\Form\Condition\Type;
use Glpi\Form\Condition\ValueOperator;
use Glpi\Form\Destination\CommonITILField\ITILActorFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ObserverField;
use Glpi\Form\Destination\CommonITILField\ObserverFieldConfig;
use Glpi\Form\Destination\FormDestinationTicket;
use Glpi\Form\Form;
use Glpi\Form\QuestionType\QuestionTypeShortText;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use Group;
use Group_User;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Ticket;
use User;

final class SubmitAnswerControllerTest extends DbTestCase
{
    use FormTesterTrait;

    public function testRedirectToCreatedItemWhenBackcreatedIsEnabled(): void
    {
        $this->login();
        $_SESSION['glpibackcreated'] = 1;

        $form = $this->createSimpleForm();
        $response = $this->submitForm($form);

        $tickets = (new Ticket())->find([], ['id DESC'], 1);
        $ticket = Ticket::getById(current($tickets)['id']);
        $this->assertSame($ticket->getLinkURL(), $response['redirect_url']);
    }

    public function testNoRedirectWhenBackcreatedIsDisabled(): void
    {
        $this->login();
        $_SESSION['glpibackcreated'] = 0;

        $form = $this->createSimpleForm();
        $response = $this->submitForm($form);

        $this->assertNull($response['redirect_url']);
    }

    public function testNoRedirectWhenCreatedItemCannotBeViewed(): void
    {
        $this->login();
        $_SESSION['glpibackcreated'] = 1;

        $form = $this->createSimpleForm();
        $tickets_count = countElementsInTable(Ticket::getTable());

        // Remove all ticket rights so the created ticket cannot be viewed
        $_SESSION['glpiactiveprofile']['ticket'] = 0;
        $response = $this->submitForm($form);

        // Ticket is created but not viewable by the current user
        $this->assertSame($tickets_count + 1, countElementsInTable(Ticket::getTable()));
        $this->assertNull($response['redirect_url']);
    }

    public function testNoRedirectWhenMultipleItemsAreCreated(): void
    {
        $this->login();
        $_SESSION['glpibackcreated'] = 1;

        $builder = new FormBuilder("Test form with multiple destinations");
        $builder->addQuestion("Name", QuestionTypeShortText::class);
        $builder->setShouldInitDestinations(false);
        $builder->addDestination(FormDestinationTicket::class, "First ticket");
        $builder->addDestination(FormDestinationTicket::class, "Second ticket");
        $form = $this->createForm($builder);
        $tickets_count = countElementsInTable(Ticket::getTable());

        $response = $this->submitForm($form);

        // Both tickets are created and viewable, but no redirection is made
        $this->assertSame($tickets_count + 2, countElementsInTable(Ticket::getTable()));
        $this->assertCount(2, $response['links_to_created_items']);
        $this->assertNull($response['redirect_url']);
    }

    public function testNoRedirectForAnonymousSubmission(): void
    {
        $builder = new FormBuilder("Test anonymous form");
        $builder->addQuestion("Name", QuestionTypeShortText::class);
        $builder->setUseDefaultAccessPolicies(false);
        $builder->addAccessControl(DirectAccess::class, new DirectAccessConfig(
            token: 'my_token',
            allow_unauthenticated: true,
        ));
        $form = $this->createForm($builder);
        $tickets_count = countElementsInTable(Ticket::getTable());

        $this->logOut();
        // Must be ignored as the user is not authenticated
        $_SESSION['glpibackcreated'] = 1;
        $response = $this->submitForm($form, ['token' => 'my_token'], [
            'altcha' => $this->solveAltchaChallenge(),
        ]);

        $this->assertSame($tickets_count + 1, countElementsInTable(Ticket::getTable()));
        $this->assertNull($response['redirect_url']);
    }

    public function testHasCreatedItemsWhenTicketIsCreated(): void
    {
        $this->login();

        $form = $this->createSimpleForm();
        $response = $this->submitForm($form);

        $this->assertTrue($response['has_created_items']);
    }

    public function testHasNoCreatedItemsWhenNoDestinationConditionMatches(): void
    {
        $this->login();
        $_SESSION['glpibackcreated'] = 1;

        $builder = new FormBuilder("Test form with conditional destination");
        $builder->addQuestion("Name", QuestionTypeShortText::class);
        $builder->setShouldInitDestinations(false);
        $builder->addDestination(FormDestinationTicket::class, "Conditional ticket");
        $builder->setDestinationCondition(
            "Conditional ticket",
            CreationStrategy::CREATED_IF,
            [
                [
                    'logic_operator' => LogicOperator::AND,
                    'item_name'      => "Name",
                    'item_type'      => Type::QUESTION,
                    'value_operator' => ValueOperator::EQUALS,
                    'value'          => "GLPI",
                ],
            ],
        );
        $form = $this->createForm($builder);
        $tickets_count = countElementsInTable(Ticket::getTable());

        // Submitted answer is "John", the condition is not met
        $response = $this->submitForm($form);

        $this->assertSame($tickets_count, countElementsInTable(Ticket::getTable()));
        $this->assertFalse($response['has_created_items']);
        $this->assertNull($response['redirect_url']);
    }

    public function testDelegationToUserInScopeIsApplied(): void
    {
        $form = $this->createFormWithSupervisorObserver();
        $delegated_user = $this->createUserWithSupervisor();
        $group = $this->createItem(Group::class, ['name' => 'Delegation group']);
        $this->createItem(Group_User::class, [
            'groups_id'       => $group->getID(),
            'users_id'        => getItemByTypeName(User::class, 'post-only', true),
            'is_userdelegate' => 1,
        ]);
        $this->createItem(Group_User::class, [
            'groups_id' => $group->getID(),
            'users_id'  => $delegated_user->getID(),
        ]);

        $this->login('post-only', 'postonly');
        $this->submitForm($form, [], ['delegation_users_id' => $delegated_user->getID()]);

        $this->assertSame(
            [$delegated_user->getID()],
            $this->getLastTicketUserActors(CommonITILActor::REQUESTER)
        );
        $this->assertSame(
            [$delegated_user->fields['users_id_supervisor']],
            $this->getLastTicketUserActors(CommonITILActor::OBSERVER)
        );
    }

    public function testDelegationToUserOutsideScopeIsIgnored(): void
    {
        $form = $this->createFormWithSupervisorObserver();
        $other_user = $this->createUserWithSupervisor();

        // post-only is not a delegate of any group
        $this->login('post-only', 'postonly');
        $this->submitForm($form, [], ['delegation_users_id' => $other_user->getID()]);

        $this->assertSame(
            [getItemByTypeName(User::class, 'post-only', true)],
            $this->getLastTicketUserActors(CommonITILActor::REQUESTER)
        );
        // The supervisor of the other user must not be added
        $this->assertSame([], $this->getLastTicketUserActors(CommonITILActor::OBSERVER));
    }

    public function testFormAdministratorBypassesPoliciesInFormEntity(): void
    {
        $form = $this->createFormWithoutPoliciesInEntity('_test_child_1');

        $this->login();
        $this->setEntity('_test_child_1', false);

        $response = $this->submitForm($form);
        $this->assertTrue($response['has_created_items']);
    }

    public function testFormAdministratorCannotSubmitFormOfAnotherEntity(): void
    {
        $form = $this->createFormWithoutPoliciesInEntity('_test_child_2');

        $this->login();
        $this->setEntity('_test_child_1', false);

        $this->expectException(AccessDeniedHttpException::class);
        $this->submitForm($form);
    }

    public function testFormAdministratorKeepsPublicLinkAccessAfterEntitySwitch(): void
    {
        $builder = new FormBuilder("Public form");
        $builder->setEntitiesId(getItemByTypeName(Entity::class, '_test_child_2', true));
        $builder->setUseDefaultAccessPolicies(false);
        $builder->addAccessControl(DirectAccess::class, new DirectAccessConfig(
            token: 'my_token',
            allow_unauthenticated: true,
        ));
        $builder->addQuestion("Name", QuestionTypeShortText::class);
        $form = $this->createForm($builder);

        $this->login();
        $this->setEntity('_test_child_2', false);
        $this->submitForm($form, ['token' => 'my_token']);

        $this->setEntity('_test_child_1', false);
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $response = $this->submitForm($form);

        $this->assertTrue($response['has_created_items']);
    }

    private function createFormWithoutPoliciesInEntity(string $entity_name): Form
    {
        $builder = new FormBuilder("Test form without policies");
        $builder->setEntitiesId(getItemByTypeName(Entity::class, $entity_name, true));
        $builder->setUseDefaultAccessPolicies(false);
        $builder->addQuestion("Name", QuestionTypeShortText::class);

        return $this->createForm($builder);
    }

    private function createFormWithSupervisorObserver(): Form
    {
        $form = $this->createSimpleForm();
        $destination = current($form->getDestinations());
        $this->updateItem(
            $destination::getType(),
            $destination->getID(),
            ['config' => [
                (new ObserverField())->getKey() => (new ObserverFieldConfig(
                    [ITILActorFieldStrategy::FORM_FILLER_SUPERVISOR]
                ))->jsonSerialize(),
            ]],
            ['config'],
        );

        return $form;
    }

    private function createUserWithSupervisor(): User
    {
        $supervisor = $this->createItem(User::class, ['name' => 'Supervisor']);
        return $this->createItem(User::class, [
            'name'                => 'Supervised user',
            'users_id_supervisor' => $supervisor->getID(),
        ]);
    }

    /** @return int[] */
    private function getLastTicketUserActors(int $type): array
    {
        $tickets = (new Ticket())->find([], ['id DESC'], 1);
        $ticket = Ticket::getById(current($tickets)['id']);

        return array_values(array_map(
            static fn(array $actor) => (int) $actor['items_id'],
            array_filter(
                $ticket->getActorsForType($type),
                static fn(array $actor) => $actor['itemtype'] === User::class
            )
        ));
    }

    private function createSimpleForm(): Form
    {
        $builder = new FormBuilder("Test form");
        $builder->addQuestion("Name", QuestionTypeShortText::class);

        return $this->createForm($builder);
    }

    private function solveAltchaChallenge(): string
    {
        $challenge = AltchaManager::getInstance()->generateChallenge();

        $number = null;
        for ($i = 0; $i <= $challenge->maxNumber; $i++) {
            if (hash_equals(hash("sha256", $challenge->salt . $i), $challenge->challenge)) {
                $number = $i;
                break;
            }
        }

        return base64_encode(json_encode([
            'algorithm' => $challenge->algorithm,
            'challenge' => $challenge->challenge,
            'number'    => $number,
            'salt'      => $challenge->salt,
            'signature' => $challenge->signature,
        ]));
    }

    private function submitForm(
        Form $form,
        array $query_parameters = [],
        array $extra_data = []
    ): array {
        $question_id = $this->getQuestionId($form, "Name");
        $uri = '/Form/SubmitAnswers';
        if ($query_parameters !== []) {
            $uri .= '?' . http_build_query($query_parameters);
        }
        $request = Request::create($uri, 'POST', [
            'forms_id'             => $form->getID(),
            "answers_$question_id" => "John",
        ] + $extra_data);

        $controller = new SubmitAnswerController(new NullLogger());
        $response = $controller->__invoke($request);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        return json_decode($response->getContent(), true);
    }
}
