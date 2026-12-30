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

namespace Glpi\Controller\Form;

use CommonDBTM;
use Glpi\Altcha\AltchaManager;
use Glpi\Controller\AbstractController;
use Glpi\Controller\Form\Utils\CanCheckAccessPolicies;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Form\AnswersHandler\AnswersHandler;
use Glpi\Form\AnswersHandler\InvalidAnswersException;
use Glpi\Form\AnswersSet;
use Glpi\Form\ApiFormSession;
use Glpi\Form\Condition\Engine;
use Glpi\Form\Condition\EngineInput;
use Glpi\Form\DelegationData;
use Glpi\Form\EndUserInputNameProvider;
use Glpi\Form\Form;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use Psr\Log\LoggerInterface;
use Session;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SubmitAnswerController extends AbstractController
{
    use CanCheckAccessPolicies;

    public function __construct(private LoggerInterface $logger) {}

    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)] // Some forms can be accessed anonymously
    #[Route(
        "/Form/SubmitAnswers",
        name: "glpi_form_submit_answers",
        methods: "POST"
    )]
    public function __invoke(Request $request): Response
    {
        $is_unauthenticated_user = !Session::isAuthenticated();
        if ($is_unauthenticated_user) {
            $altcha = $request->request->getString('altcha');
            if (!AltchaManager::getInstance()->verifySolution($altcha)) {
                throw new BadRequestHttpException();
            }
        }

        $form = $this->loadSubmittedForm($request);
        $this->checkFormAccessPolicies($form, $request);

        if (ApiFormSession::isActive()) {
            $previous_result = ApiFormSession::getResult();
            if ($previous_result !== null) {
                return new JsonResponse($previous_result);
            }
        }

        try {
            $answers = $this->saveSubmittedAnswers($form, $request);
            $created_items = $answers->getCreatedItems();
            $links = $answers->getLinksToCreatedItems($created_items);

            if ($is_unauthenticated_user) {
                AltchaManager::getInstance()->removeChallenge($altcha);
            }

            $result = [
                'message'                => __("Your form has been submitted successfully."),
                'created_items'          => array_map(
                    fn(CommonDBTM $item): array => ['itemtype' => $item::class, 'id' => $item->getID()],
                    array_values(array_filter(
                        $created_items,
                        fn(CommonDBTM $item): bool => $item->can($item->getID(), READ),
                    )),
                ),
                'links_to_created_items' => $links,
                'redirect_url'           => $this->getRedirectUrl($created_items),
            ];
            if (ApiFormSession::isActive()) {
                ApiFormSession::saveResult($result);
            }

            return new JsonResponse($result);
        } catch (InvalidAnswersException $e) {
            return new JsonResponse([
                'errors' => $e->getMessages(),
            ], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $th) {
            $this->logger->error(
                sprintf(
                    'An error occured during the form `%s` submission: %s',
                    $form->getName(),
                    $th->getMessage(),
                ),
                ['exception' => $th]
            );

            $messages = [];
            if (isset($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR])) {
                $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR];
                unset($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR]);
            }

            return new JsonResponse([
                'errors' => $messages,
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Get the URL of the first created item that the current user can view.
     *
     * @param CommonDBTM[] $created_items
     *
     * @return string|null URL of the item, null if the "backcreated" preference
     *                     is disabled, multiple items are created, or the user has no right to see the item.
     */
    private function getRedirectUrl(array $created_items): ?string
    {
        if (
            !($_SESSION['glpibackcreated'] ?? false)
            || count($created_items) > 1
        ) {
            return null;
        }

        foreach ($created_items as $item) {
            if ($item->canViewItem()) {
                return $item->getLinkURL();
            }
        }

        return null;
    }

    private function loadSubmittedForm(Request $request): Form
    {
        $forms_id = $request->request->getInt("forms_id");
        if (!$forms_id) {
            throw new BadRequestHttpException();
        }

        $form = Form::getById($forms_id);
        if (!$form instanceof Form) {
            throw new NotFoundHttpException();
        }

        return $form;
    }

    private function saveSubmittedAnswers(
        Form $form,
        Request $request
    ): AnswersSet {
        $post = $request->request->all();
        $provider = new EndUserInputNameProvider();

        $delegated_users_id = $request->request->getInt('delegation_users_id', 0) ?: null;
        $delegation = new DelegationData(
            $delegated_users_id,
            $delegated_users_id !== null
                ? $request->request->getBoolean('delegation_use_notification', false)
                : null,
            $request->request->getString('delegation_alternative_email', '') ?: null
        );
        $answers    = $provider->getAnswers($post);
        $files      = $provider->getFiles($post, $answers);
        if ($answers === []) {
            throw new BadRequestHttpException();
        }

        // Not part of `validateAnswers()`, which also validates each section before the form can be submitted
        $visibility = (new Engine($form, new EngineInput($answers)))->computeVisibility();
        if (!$visibility->isFormVisible()) {
            throw new InvalidAnswersException([__('This form cannot be submitted with the current answers.')]);
        }

        $handler = AnswersHandler::getInstance();

        // Check if answers are valid
        $validation = $handler->validateAnswers($form, $answers);
        if (!$validation->isValid()) {
            throw InvalidAnswersException::fromValidationResult($validation);
        }

        $answers = $handler->removeUnusedAnswers($form, $answers);
        $answers = $handler->saveAnswers(
            $form,
            $answers,
            Session::getLoginUserID(),
            $files,
            $delegation
        );

        return $answers;
    }
}
