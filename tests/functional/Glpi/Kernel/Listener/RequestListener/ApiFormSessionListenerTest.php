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

namespace tests\units\Glpi\Kernel\Listener\RequestListener;

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\SessionExpiredException;
use Glpi\Form\ApiFormSession;
use Glpi\Form\Form;
use Glpi\Kernel\Listener\RequestListener\ApiFormSessionListener;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ApiFormSessionListenerTest extends DbTestCase
{
    use FormTesterTrait;

    private const TOKEN_ID = 'api-form-listener-test-token';

    /** @return iterable<string, array{string}> */
    public static function allowedPaths(): iterable
    {
        foreach ([
            '/Form/ApiSession', '/Form/Render/{form}', '/Form/SubmitAnswers', '/Form/ValidateAnswers',
            '/Form/Condition/Engine', '/Form/Delegation', '/Form/Question/ActorsDropdown',
            '/Form/Question/DropdownValues', '/ajax/fileupload.php', '/ajax/getDropdownValue.php',
            '/ajax/getDropdownUsers.php', '/front/document.send.php',
            '/plugins/declaring/FormWidget', '/marketplace/declaring/FormWidget',
        ] as $path) {
            yield $path => [$path];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function refusedPaths(): iterable
    {
        foreach ([
            '/', '/Helpdesk', '/ServiceCatalog', '/Session/ChangeProfile', '/Session/ChangeEntity',
            '/front/preference.php', '/front/user.form.php', '/front/ticket.php', '/front/central.php',
            '/ajax/common.tabs.php', '/ajax/massiveaction.php', '/ajax/2fa.php', '/ajax/dropdownAllItems.php', '/ReAuth/Prompt', '/MFA/Verify',
            '/Form/Export', '/Form/Import', '/Form/Translation/1/fr_FR', '/Form/Render/{other}', '/Form/Render/{form}/more',
            '/Form/%52ender/{form}', '/front/preference.php/Form/SubmitAnswers', '/Form/SubmitAnswers/../../front/preference.php',
            '/plugins/declaring/Config', '/plugins/declaring/FormWidget/more', '/plugins/silent/FormWidget',
        ] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('allowedPaths')]
    public function testPagesOfTheFormAreAvailable(string $path): void
    {
        $form = $this->openForm();
        ApiFormSession::registerPluginPath('declaring', '#^/FormWidget$#');

        $this->request(str_replace('{form}', (string) $form->getID(), $path));

        $this->assertTrue(ApiFormSession::isActive());
    }

    #[DataProvider('refusedPaths')]
    public function testOtherPagesAreRefused(string $path): void
    {
        $form = $this->openForm();
        ApiFormSession::registerPluginPath('declaring', '#^/FormWidget$#');

        $this->expectException(AccessDeniedHttpException::class);
        $this->request(strtr($path, ['{form}' => $form->getID(), '{other}' => $form->getID() + 1]));
    }

    public function testRegularSessionsAreNotRestricted(): void
    {
        $this->login('post-only');

        $this->request('/front/preference.php');

        $this->assertNotFalse(Session::getLoginUserID());
    }

    public function testSessionIsClosedWhenTheAccountIsDisabled(): void
    {
        global $DB;

        $this->openForm();
        $DB->update('glpi_users', ['is_active' => 0], ['id' => Session::getLoginUserID()]);

        $this->assertSessionIsClosed();
    }

    public function testSessionIsClosedWhenTheClientIsDisabled(): void
    {
        global $DB;

        $this->openForm();
        $DB->update('glpi_oauthclients', ['is_active' => 0], ['identifier' => TU_OAUTH_CLIENT_ID]);

        $this->assertSessionIsClosed();
    }

    public function testExpiredSessionIsClosed(): void
    {
        $this->openForm();
        $_SESSION['glpi_api_form']['expires_at'] = time() - 1;

        $this->assertSessionIsClosed();
    }

    public function testExpiredSessionDoesNotPreventOpeningAnotherForm(): void
    {
        $this->openForm();
        $form = $this->createForm((new FormBuilder())->setEntitiesId(0)->setIsRecursive(1));
        $code = ApiFormSession::createCode($form, TU_OAUTH_CLIENT_ID, self::TOKEN_ID);
        $_SESSION['glpi_api_form']['expires_at'] = time() - 1;

        $this->request('/Form/ApiSession');

        $this->assertSame($form->getID(), ApiFormSession::open($code));
        $this->assertFalse(ApiFormSession::isExpired());
    }

    private function assertSessionIsClosed(): void
    {
        try {
            $this->request('/Form/SubmitAnswers');
            $this->fail('The session should be closed.');
        } catch (SessionExpiredException) {
            $this->assertFalse(Session::getLoginUserID());
        }
    }

    private function openForm(): Form
    {
        global $DB;

        $form = $this->createForm((new FormBuilder())->setEntitiesId(0)->setIsRecursive(1));
        $this->login('post-only');
        $DB->insert('glpi_oauth_access_tokens', [
            'identifier'      => self::TOKEN_ID,
            'client'          => TU_OAUTH_CLIENT_ID,
            'date_expiration' => date('Y-m-d H:i:s', time() + HOUR_TIMESTAMP),
            'user_identifier' => (string) Session::getLoginUserID(),
            'scopes'          => '["api"]',
        ]);
        $this->assertNotNull(ApiFormSession::open(ApiFormSession::createCode($form, TU_OAUTH_CLIENT_ID, self::TOKEN_ID)));

        return $form;
    }

    private function request(string $path): void
    {
        (new ApiFormSessionListener())->onKernelRequest(new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create($path),
            HttpKernelInterface::MAIN_REQUEST
        ));
    }
}
