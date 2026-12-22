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

namespace tests\units\Glpi\Controller\User;

use Entity;
use Glpi\Controller\User\InfoCardController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\Glpi\Security\ReAuth\ReAuthTrait;
use Profile;
use Session;
use Symfony\Component\HttpFoundation\Request;
use User;

final class InfoCardControllerTest extends DbTestCase
{
    use ReAuthTrait;

    public function setUp(): void
    {
        parent::setUp();
        $this->resetReAuthManager();
    }

    public function tearDown(): void
    {
        $this->restoreWebContext();
        $this->resetReAuthManager();
        parent::tearDown();
    }

    private function getInfoCard(int $users_id): string
    {
        $this->fakeWebContext(
            request_uri: '/User/InfoCard/' . $users_id,
            xml_http_request: true,
        );

        $response = (new InfoCardController())->__invoke(
            Request::create('/User/InfoCard/' . $users_id),
            $users_id
        );

        $this->assertSame(200, $response->getStatusCode());
        return (string) $response->getContent();
    }

    public function testInfoCardIsDisplayedWithoutReauthentication(): void
    {
        $this->login('tech', 'tech');
        $this->setReauthenticated(false);
        $users_id = getItemByTypeName(User::class, 'normal', true);

        // Ensure the context really requires a re-authentication for users
        $this->fakeWebContext();
        $this->assertTrue(User::isUserReauthenticationNeeded());

        $this->assertStringContainsString('user-info-card', $this->getInfoCard($users_id));
    }

    public function testInfoCardIsDisplayedWhenReauthenticated(): void
    {
        $this->login('tech', 'tech');
        $this->setReauthenticated(true);
        $users_id = getItemByTypeName(User::class, 'normal', true);

        $this->assertStringContainsString('user-info-card', $this->getInfoCard($users_id));
    }

    public function testInfoCardIsDeniedWithoutUserReadRight(): void
    {
        $this->login('tech', 'tech');
        $this->setReauthenticated(false);
        $users_id = getItemByTypeName(User::class, 'normal', true);
        $_SESSION['glpiactiveprofile'][User::$rightname] = 0;

        $this->expectException(AccessDeniedHttpException::class);
        $this->getInfoCard($users_id);
    }

    public function testInfoCardIsDeniedForUserOutsideActiveEntities(): void
    {
        $this->login();
        $child_1 = getItemByTypeName(Entity::class, '_test_child_1', true);
        $child_2 = getItemByTypeName(Entity::class, '_test_child_2', true);

        $user = $this->createItem(User::class, [
            'name'          => $this->getUniqueString(),
            '_profiles_id'  => getItemByTypeName(Profile::class, 'Self-Service', true),
            '_entities_id'  => $child_2,
            '_is_recursive' => 0,
        ], ['_profiles_id', '_entities_id', '_is_recursive']);

        $this->assertTrue(Session::changeActiveEntities($child_1));
        $this->setReauthenticated(false);

        $this->expectException(AccessDeniedHttpException::class);
        $this->getInfoCard($user->getID());
    }
}
