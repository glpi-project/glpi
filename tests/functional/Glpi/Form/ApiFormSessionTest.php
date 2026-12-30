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

namespace tests\units\Glpi\Form;

use Change;
use CommonDBTM;
use DB;
use Document;
use Entity;
use Glpi\Controller\Form\Condition\EngineController;
use Glpi\Controller\Form\QuestionActorsDropdownController;
use Glpi\Controller\Form\QuestionDropdownValuesController;
use Glpi\Controller\Form\RendererController;
use Glpi\Controller\Form\SubmitAnswerController;
use Glpi\Controller\Form\ValidateAnswerController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Form\ApiFormSession;
use Glpi\Form\Destination\FormDestinationChange;
use Glpi\Form\Dropdown\FormActorsDropdown;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\QuestionTypeShortText;
use Glpi\Kernel\Listener\RequestListener\SessionVariables;
use Glpi\OAuth\AccessTokenRepository;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use PHPUnit\Framework\Attributes\TestWith;
use Profile;
use Profile_User;
use Psr\Log\NullLogger;
use Session;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Ticket;
use User;

use function Safe\json_decode;

final class ApiFormSessionTest extends DbTestCase
{
    use FormTesterTrait;

    private const TOKEN_ID = 'api-form-session-test-token';

    public function testCodeOpensASessionInTheSameContext(): void
    {
        $form = $this->createMandatoryForm();
        $this->login('post-only');
        $this->setEntity('_test_child_1', false);
        $users_id = Session::getLoginUserID();
        $code = $this->createCode($form);
        $this->logOut();

        $this->assertSame($form->getID(), ApiFormSession::open($code));
        $this->assertSame($users_id, Session::getLoginUserID());
        $this->assertSame('helpdesk', Session::getCurrentInterface());
        $this->assertSame(getItemByTypeName(Entity::class, '_test_child_1', true), Session::getActiveEntity());
        $this->assertTrue(ApiFormSession::isActive());
    }

    public function testCodeCanBeUsedOnlyOnce(): void
    {
        $form = $this->createMandatoryForm();
        $this->login('post-only');
        $code = $this->createCode($form);

        $this->assertNotNull(ApiFormSession::open($code));
        $this->assertNull(ApiFormSession::open($code));
    }

    public function testCodeBeingUsedByAnotherRequestIsRefused(): void
    {
        $form = $this->createMandatoryForm();
        $this->login('post-only');
        $code = $this->createCode($form);
        $lock = 'api_form_' . substr(hash('sha256', $code), 0, 16);
        $other_connection = new DB();
        $this->assertTrue($other_connection->getLock($lock));

        try {
            $this->assertNull(ApiFormSession::open($code));
        } finally {
            $other_connection->releaseLock($lock);
        }
    }

    public function testSessionExpiresSoonerOnceTheFormIsSubmitted(): void
    {
        $form = $this->openMandatoryForm();
        $this->assertEqualsWithDelta(time() + HOUR_TIMESTAMP, $_SESSION['glpi_api_form']['expires_at'], 5);

        $this->submit($form, 'John');

        $this->assertEqualsWithDelta(time() + 5 * MINUTE_TIMESTAMP, $_SESSION['glpi_api_form']['expires_at'], 5);
    }

    public function testEntityAndProfileCannotBeForced(): void
    {
        $this->openMandatoryForm();
        $entities = $_SESSION['glpiactiveentities'];
        $profiles_id = $_SESSION['glpiactiveprofile']['id'];

        (new SessionVariables())->onKernelRequest(new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/Form/Render/1', 'GET', [
                'force_entity'  => getItemByTypeName(Entity::class, '_test_child_1', true),
                'force_profile' => getItemByTypeName(Profile::class, 'Super-Admin', true),
            ]),
            HttpKernelInterface::MAIN_REQUEST
        ));

        $this->assertSame($entities, $_SESSION['glpiactiveentities']);
        $this->assertSame($profiles_id, $_SESSION['glpiactiveprofile']['id']);
    }

    public function testUnknownCodeIsRefused(): void
    {
        $this->assertNull(ApiFormSession::open(''));
        $this->assertNull(ApiFormSession::open('unknown'));
    }

    public function testExpiredCodeIsRefused(): void
    {
        $form = $this->createMandatoryForm();
        $this->login('post-only');
        $code = $this->createCode($form);

        global $GLPI_CACHE;
        $cached = 'api_form_code_' . hash('sha256', $code);
        $GLPI_CACHE->set($cached, ['expires_at' => time() - 1] + $GLPI_CACHE->get($cached));

        $this->assertNull(ApiFormSession::open($code));
    }

    public function testDisabledUserIsRefused(): void
    {
        global $DB;

        $form = $this->createMandatoryForm();
        $this->login('post-only');
        $code = $this->createCode($form);
        $DB->update(User::getTable(), ['is_active' => 0], ['id' => Session::getLoginUserID()]);
        $this->logOut();

        $this->assertNull(ApiFormSession::open($code));
        $this->assertFalse(Session::getLoginUserID());
    }

    public function testSubmittingTwiceReturnsTheFirstTicket(): void
    {
        $form = $this->openMandatoryForm();
        $tickets_count = countElementsInTable(Ticket::getTable());

        $first = $this->submit($form, 'John');
        $second = $this->submit($form, 'John');

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame($tickets_count + 1, countElementsInTable(Ticket::getTable()));
        $created_items = json_decode($first->getContent(), true)['created_items'];
        $this->assertSame(Ticket::class, $created_items[0]['itemtype']);
        $this->assertNotFalse(Ticket::getById($created_items[0]['id']));
    }

    public function testInvalidAnswersAreExplainedAndCanBeFixed(): void
    {
        $form = $this->openMandatoryForm();

        $refused = $this->submit($form, '');
        $this->assertSame(400, $refused->getStatusCode());
        $this->assertSame(['Name: This field is mandatory'], json_decode($refused->getContent(), true)['errors']);

        $this->assertSame(200, $this->submit($form, 'John')->getStatusCode());
    }

    public function testAnotherFormCannotBeSubmitted(): void
    {
        $other_form = $this->createMandatoryForm();
        $this->openMandatoryForm();

        $this->expectException(AccessDeniedHttpException::class);
        $this->submit($other_form, 'John');
    }

    /** @param class-string $controller */
    #[TestWith([EngineController::class])]
    #[TestWith([QuestionDropdownValuesController::class])]
    #[TestWith([ValidateAnswerController::class])]
    public function testDataOfAnotherFormIsNotAvailable(string $controller): void
    {
        $other_form = $this->createMandatoryForm();
        $this->openMandatoryForm();

        $this->expectException(AccessDeniedHttpException::class);
        (new $controller())(Request::create('/', 'POST', [
            'form_id'     => $other_form->getID(),
            'forms_id'    => $other_form->getID(),
            'question_id' => $this->getQuestionId($other_form, 'Name'),
        ]));
    }

    public function testActorsAreAvailableForTheOpenedFormOnly(): void
    {
        $other_form = $this->createMandatoryForm();
        $form = $this->openMandatoryForm();

        $this->assertSame(200, $this->fetchActors($form)->getStatusCode());

        $this->expectException(AccessDeniedHttpException::class);
        $this->fetchActors($other_form);
    }

    public function testOnlyDocumentsOfTheOpenedFormAreAvailable(): void
    {
        $form = $this->createMandatoryForm();
        $other_form = $this->createMandatoryForm();
        $question = Question::getById($this->getQuestionId($form, 'Name'));
        $form_document = $this->addDocumentToItem('form.txt', 'form', $form);
        $question_document = $this->addDocumentToItem('question.txt', 'question', $question);
        $other_document = $this->addDocumentToItem('other.txt', 'other', $other_form);

        $this->login('post-only');
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'My ticket',
            'content'     => 'My ticket',
            'entities_id' => Session::getActiveEntity(),
        ]);
        $ticket_document = $this->addDocumentToItem('ticket.txt', 'ticket', $ticket);
        $this->login('post-only');
        $this->assertTrue($this->canViewDocument($other_document, $other_form));
        $this->assertTrue($this->canViewDocument($ticket_document, $ticket));

        ApiFormSession::open($this->createCode($form));

        $this->assertTrue($this->canViewDocument($form_document, $form));
        $this->assertTrue($this->canViewDocument($question_document, $question));
        $this->assertFalse($this->canViewDocument($other_document, $other_form));
        $this->assertFalse($this->canViewDocument($ticket_document, $ticket));
        $this->assertFalse($ticket_document->canViewFile());
    }

    public function testSectionOfAnotherFormCannotBeValidated(): void
    {
        $other_section = current($this->createMandatoryForm()->getSections());
        $form = $this->openMandatoryForm();

        $this->expectException(BadRequestHttpException::class);
        (new ValidateAnswerController())(Request::create('/Form/ValidateAnswers', 'POST', [
            'forms_id'     => $form->getID(),
            'section_uuid' => $other_section->fields['uuid'],
        ]));
    }

    public function testLinksToOtherPagesAreHidden(): void
    {
        $form = $this->createMandatoryForm();
        $this->login('post-only');
        $this->assertStringContainsString('See my tickets', $this->render($form));

        ApiFormSession::open($this->createCode($form));

        $embedded_page = $this->render($form);
        $this->assertStringContainsString('Form submitted', $embedded_page);
        $this->assertStringNotContainsString('See my tickets', $embedded_page);
        $this->assertStringNotContainsString('Take me home', $embedded_page);
    }

    public function testFormCannotBeSubmittedFromAnotherEntity(): void
    {
        $form = $this->openMandatoryForm();
        $this->setEntity('_test_child_1', false);

        $this->expectException(AccessDeniedHttpException::class);
        $this->submit($form, 'John');
    }

    public function testOtherProfilesOfTheUserAreNotAvailable(): void
    {
        $form = $this->createMandatoryForm();
        $this->login('glpi', 'glpi');
        $this->createItem(Profile_User::class, [
            'users_id'     => Session::getLoginUserID(),
            'profiles_id'  => getItemByTypeName(Profile::class, 'Self-Service', true),
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        Session::initEntityProfiles(Session::getLoginUserID());
        Session::changeProfile(getItemByTypeName(Profile::class, 'Self-Service', true));

        ApiFormSession::open($this->createCode($form));

        $this->assertSame(
            [getItemByTypeName(Profile::class, 'Self-Service', true)],
            array_keys($_SESSION['glpiprofiles'])
        );
    }

    public function testCodeIsRefusedOnceTheTokenIsRevoked(): void
    {
        $form = $this->createMandatoryForm();
        $this->login('post-only');
        $code = $this->createCode($form);
        (new AccessTokenRepository())->revokeAccessToken(self::TOKEN_ID);

        $this->assertNull(ApiFormSession::open($code));
    }

    #[TestWith([['allowed_ips' => '192.0.2.1']])]
    #[TestWith([['is_active' => 0]])]
    public function testClientRestrictionsApplyToTheSession(array $restriction): void
    {
        global $DB;

        $this->openMandatoryForm();
        $this->assertTrue(ApiFormSession::isClientAllowed());

        $DB->update('glpi_oauthclients', $restriction, ['identifier' => TU_OAUTH_CLIENT_ID]);

        $this->assertFalse(ApiFormSession::isClientAllowed());
    }

    public function testUserWithoutProfileLeavesNoSession(): void
    {
        global $DB;

        $form = $this->createMandatoryForm();
        $this->login('post-only');
        $code = $this->createCode($form);
        $DB->delete(Profile_User::getTable(), ['users_id' => Session::getLoginUserID()]);
        $this->logOut();

        $this->assertNull(ApiFormSession::open($code));
        $this->assertFalse(Session::getLoginUserID());
    }

    public function testCreatedItemsTheUserCannotSeeAreNotListed(): void
    {
        $builder = new FormBuilder();
        $builder->setEntitiesId(0);
        $builder->setIsRecursive(1);
        $builder->addQuestion('Name', QuestionTypeShortText::class);
        $builder->addDestination(FormDestinationChange::class, 'Change');
        $form = $this->createForm($builder);
        $this->login('post-only');
        ApiFormSession::open($this->createCode($form));

        $result = json_decode($this->submit($form, 'John')->getContent(), true);

        $this->assertSame([Ticket::class], array_column($result['created_items'], 'itemtype'));
        $this->assertSame(1, countElementsInTable(Change::getTable(), ['name' => $form->fields['name']]));
    }

    private function openMandatoryForm(): Form
    {
        $form = $this->createMandatoryForm();
        $this->login('post-only');
        ApiFormSession::open($this->createCode($form));

        return $form;
    }

    private function createCode(Form $form): string
    {
        global $DB;

        $DB->updateOrInsert('glpi_oauth_access_tokens', [
            'client'          => TU_OAUTH_CLIENT_ID,
            'date_expiration' => date('Y-m-d H:i:s', time() + HOUR_TIMESTAMP),
            'user_identifier' => (string) Session::getLoginUserID(),
            'scopes'          => '["api"]',
        ], ['identifier' => self::TOKEN_ID]);

        return ApiFormSession::createCode($form, TU_OAUTH_CLIENT_ID, self::TOKEN_ID);
    }

    private function createMandatoryForm(): Form
    {
        $builder = new FormBuilder();
        $builder->setEntitiesId(0);
        $builder->setIsRecursive(1);
        $builder->addQuestion('Name', QuestionTypeShortText::class, is_mandatory: true);

        return $this->createForm($builder);
    }

    private function canViewDocument(Document $document, CommonDBTM $item): bool
    {
        return $document->canViewFile(['itemtype' => $item::class, 'items_id' => $item->getID()]);
    }

    private function fetchActors(Form $form): Response
    {
        $options = ['allowed_types' => [User::class], 'right_for_users' => 'all', 'group_conditions' => []];

        return (new QuestionActorsDropdownController())(Request::create('/Form/Question/ActorsDropdown', 'POST', [
            'form_id'     => $form->getID(),
            '_idor_token' => Session::getNewIDORToken(FormActorsDropdown::class, $options),
        ] + $options));
    }

    private function render(Form $form): string
    {
        $request = Request::create('/Form/Render/' . $form->getID());
        $request->attributes->set('id', $form->getID());

        ob_start();
        $response = (new RendererController())($request);

        return ob_get_clean() . $response->getContent();
    }

    private function submit(Form $form, string $answer): JsonResponse
    {
        $question_id = $this->getQuestionId($form, 'Name');
        $response = (new SubmitAnswerController(new NullLogger()))(Request::create('/Form/SubmitAnswers', 'POST', [
            'forms_id'             => $form->getID(),
            "answers_$question_id" => $answer,
        ]));
        $this->assertInstanceOf(JsonResponse::class, $response);

        return $response;
    }
}
