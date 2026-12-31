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

declare(strict_types=1);

namespace Glpi\Controller\Security;

use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use Glpi\Security\ReAuth\ReAuthManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

class ReAuthController extends AbstractController
{
    public function __construct(
        private readonly ReAuthManager $reAuthManager,
    ) {}

    /**
     * @param bool $failed Set by out of band strategies coming back from a failed verification
     */
    #[Route(
        path: "/ReAuth/Prompt",
        name: "reauth_prompt",
        methods: ['GET']
    )]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
    public function prompt(#[MapQueryParameter] bool $failed = false): Response
    {
        $this->checkReAuthAccess();

        return $this->render(
            'pages/reauth/prompt.html.twig',
            [
                ...$this->buildTemplateContext(),
                'failed' => $failed,
            ]
        );
    }

    #[Route(
        path: "/ReAuth/Verify",
        name: "reauth_verify",
        methods: ['POST']
    )]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
    public function verify(Request $request): Response
    {
        $this->checkReAuthAccess();

        if ($this->reAuthManager->verify($request)) {
            $this->reAuthManager->authenticate();

            return $this->render('pages/redirect_post.html.twig', [
                'http_method' => $this->reAuthManager->getRequestedMethod(),
                'url'         => $this->reAuthManager->getRequestedURL(),
                'replay_data' => $this->reAuthManager->getReplayData(),
            ]);
        }

        return $this->prompt(true);
    }

    /**
     * @return array{cancel_url: string, label: string, template: string, verify_url: string, verify_http_method: string}
     */
    private function buildTemplateContext(): array
    {
        return [
            'cancel_url'         => $this->reAuthManager->getOriginURL(),
            'label'              => $this->reAuthManager->getLabel(),
            'template'           => $this->reAuthManager->getPromptTemplate(),
            'verify_url'         => $this->reAuthManager->getVerifyUrl(),
            'verify_http_method' => $this->reAuthManager->getVerifyHttpMethod(),
        ];
    }
    /**
     * Users with an expired password have a session without profile nor rights
     * (see front/updatepassword.php), that Session::checkLoginUser() considers invalid.
     * They must still be able to re-authenticate to update their password.
     */
    private function checkReAuthAccess(): void
    {
        if (\Session::mustChangePassword()) {
            if (\Session::getLoginUserID() === false) {
                throw new AccessDeniedHttpException();
            }
            return;
        }

        \Session::checkLoginUser();
    }
}
