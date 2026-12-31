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

namespace tests\units\Glpi\Controller\Security;

use Glpi\Controller\Security\ReAuthController;
use Glpi\Exception\SessionExpiredException;
use Glpi\Security\ReAuth\ReAuthManager;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\Glpi\Security\ReAuth\ReAuthTrait;
use PHPUnit\Framework\Attributes\Group;
use Safe\DateTime;
use Symfony\Component\HttpFoundation\Request;

#[Group('reauth')]
final class ReAuthControllerTest extends DbTestCase
{
    use ReAuthTrait;

    public function tearDown(): void
    {
        // The manager caches the resolved strategy: do not leak the CAS one to other tests.
        $this->resetReAuthManager();

        parent::tearDown();
    }

    /** Returns a 200 response containing the verify action URL. */
    public function testPromptRendersTheReAuthForm(): void
    {
        // --- arrange ---
        $this->login();
        $controller = new ReAuthController($this->getReAuthManager());

        // --- act ---
        $response = $controller->prompt();

        // --- assert : the strategy's verify URL appears as the form action ---
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('/ReAuth/Verify', $response->getContent());
    }

    /** Sets glpi_reauth_until in session when the correct password is submitted. */
    public function testVerifyReAuthenticatesUser(): void
    {
        // --- arrange : logged-in user, not yet re-authenticated ---
        $this->login();
        unset($_SESSION['glpi_reauth_until']);
        $expected_reauth_until = (new DateTime($_SESSION['glpi_currenttime']))->getTimestamp() + ReAuthManager::REAUTH_DELAY_SECONDS;
        $controller = new ReAuthController($this->getReAuthManager());

        // --- act : submit the correct password ---
        $response = $controller->verify(Request::create('/ReAuth/Verify', 'POST', ['user_input' => TU_PASS]));

        // --- assert : a fresh reauth window is opened ---
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($expected_reauth_until, $_SESSION['glpi_reauth_until']);
        // The replayed request must carry the parameter asking for the origin page to be restored,
        // which also pins the data the controller hands over to the replay template.
        $this->assertStringContainsString(
            ReAuthManager::RESTORE_REFERER_PARAM,
            (string) $response->getContent()
        );
    }

    /** Re-renders the prompt without setting glpi_reauth_until when a wrong password is submitted. */
    public function testVerifyDoesNotReAuthenticate(): void
    {
        // --- arrange : logged-in user, not yet re-authenticated ---
        $this->login();
        unset($_SESSION['glpi_reauth_until']);
        $controller = new ReAuthController($this->getReAuthManager());

        // --- act : submit a wrong password ---
        $response = $controller->verify(Request::create('/ReAuth/Verify', 'POST', ['user_input' => 'wrong-password']));

        // --- assert : the prompt is re-rendered and no reauth window is opened ---
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('/ReAuth/Verify', $response->getContent());
        $this->assertArrayNotHasKey('glpi_reauth_until', $_SESSION);
    }

    /** Out of band strategies coming back from a failed verification display the failure. */
    public function testPromptDisplaysFailure(): void
    {
        // --- arrange ---
        $this->login();
        $controller = new ReAuthController($this->getReAuthManager());

        // --- act ---
        $failed = $controller->prompt(true);
        $not_failed = $controller->prompt();

        // --- assert ---
        $this->assertStringContainsString('Authentication failure', (string) $failed->getContent());
        $this->assertStringNotContainsString('Authentication failure', (string) $not_failed->getContent());
    }

    /** A submission to the core verify endpoint while CAS is selected re-renders the prompt. */
    public function testVerifyPostDoesNotReAuthenticateWhenCasIsSelected(): void
    {
        // --- arrange ---
        $this->loginWithCasSession();
        $controller = new ReAuthController($this->getReAuthManager());

        // --- act ---
        $response = $controller->verify(Request::create('/ReAuth/Verify', 'POST', ['user_input' => TU_PASS]));

        // --- assert ---
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('/ReAuth/CAS', (string) $response->getContent());
        $this->assertArrayNotHasKey('glpi_reauth_until', $_SESSION);
    }

    /** A user with an expired password (session without profile) can display the prompt. */
    public function testPromptAllowsExpiredPasswordSession(): void
    {
        // --- arrange : simulate the limited session of a user with an expired password ---
        $this->login();
        $_SESSION['glpi_password_expired'] = 1;
        unset($_SESSION['glpiactiveprofile'], $_SESSION['glpiactive_entity']);
        $controller = new ReAuthController($this->getReAuthManager());

        // --- act ---
        $response = $controller->prompt();

        // --- assert : the prompt is rendered instead of rejecting the session ---
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('/ReAuth/Verify', $response->getContent());
    }

    /** A session without profile is still rejected when the password is not expired. */
    public function testPromptRejectsSessionWithoutProfile(): void
    {
        // --- arrange : session without profile, password not expired ---
        $this->login();
        unset($_SESSION['glpi_password_expired'], $_SESSION['glpiactiveprofile'], $_SESSION['glpiactive_entity']);
        $controller = new ReAuthController($this->getReAuthManager());

        // --- assert : the strict check is still applied ---
        $this->expectException(SessionExpiredException::class);

        // --- act ---
        $controller->prompt();
    }
}
