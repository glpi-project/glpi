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

namespace tests\units\Glpi\Controller\ItemType\Form;

use Glpi\Controller\ItemType\Form\AuthMailFormController;
use Glpi\Exception\RedirectException;
use Glpi\Http\RedirectResponse as GlpiRedirectResponse;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\Glpi\Security\ReAuth\ReAuthTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class AuthMailFormControllerTest extends DbTestCase
{
    use ReAuthTrait;

    public function tearDown(): void
    {
        $this->restoreWebContext();
        parent::tearDown();
    }

    private function makeTestRequest(): Request
    {
        $request = Request::create('/front/authmail.form.php', 'POST');
        $request->request->set('test', '1');
        $request->request->set('imap_string', '{127.0.0.1:9998/imap/novalidate-cert}INBOX');
        $request->request->set('imap_login', 'probe');
        $request->request->set('imap_password', 'probe');
        return $request;
    }

    private function makeController(): AuthMailFormController
    {
        return new class extends AuthMailFormController {
            public bool $called = false;

            public function handleTestAction(Request $request): GlpiRedirectResponse
            {
                $this->called = true;
                return new GlpiRedirectResponse('/');
            }
        };
    }

    public function testTestActionRequiresConfigUpdateRight(): void
    {
        $this->login('normal', 'normal');
        $this->fakeWebContext();
        $_SESSION['glpiactiveprofile']['config'] = READ;
        $this->setReauthenticated(true);

        $controller = $this->makeController();
        try {
            $controller->__invoke($this->makeTestRequest());
            $this->fail('Expected AccessDeniedHttpException');
        } catch (AccessDeniedHttpException) {
            // expected: config READ is not sufficient to run the connection test
        }
        $this->assertFalse($controller->called, 'Connection test must not run without config UPDATE right');
    }

    public function testTestActionRequiresReauthentication(): void
    {
        $this->login('glpi', 'glpi');
        $this->fakeWebContext();
        $_SESSION['glpiactiveprofile']['config'] = UPDATE;
        $this->setReauthenticated(false);

        $controller = $this->makeController();
        try {
            $controller->__invoke($this->makeTestRequest());
            $this->fail('Expected reauthentication to be required');
        } catch (RedirectException $e) {
            // expected: redirect to the re-authentication prompt
            $this->assertStringContainsString('/ReAuth/Prompt', $e->getResponse()->getTargetUrl());
        }
        $this->assertFalse($controller->called, 'Connection test must not run without re-authentication');
    }

    public function testTestActionAllowedWithConfigUpdateRightAndReauth(): void
    {
        $this->login('glpi', 'glpi');
        $this->fakeWebContext();
        $_SESSION['glpiactiveprofile']['config'] = UPDATE;
        $this->setReauthenticated(true);

        $controller = $this->makeController();
        $response = $controller->__invoke($this->makeTestRequest());
        $this->assertTrue($controller->called, 'Authorized user must be able to run the connection test');
        $this->assertInstanceOf(GlpiRedirectResponse::class, $response);
    }
}
