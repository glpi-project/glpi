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
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Http\SessionManager;
use Glpi\Kernel\Listener\ControllerListener\FirewallStrategyListener;
use Glpi\Tests\DbTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class AuthMailFormControllerTest extends DbTestCase
{
    public function testConnectionTestRequiresConfigUpdate(): void
    {
        $this->login();
        $_SESSION['glpiactiveprofile']['config'] = READ;

        $this->expectException(AccessDeniedHttpException::class);
        $this->applyFirewall();
    }

    public function testConnectionTestAllowedWithConfigUpdate(): void
    {
        $this->login();
        $_SESSION['glpiactiveprofile']['config'] = READ | UPDATE;

        $this->applyFirewall();
    }

    private function applyFirewall(): void
    {
        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            new AuthMailFormController(),
            Request::create('/front/authmail.form.php', 'POST', ['test' => 1]),
            HttpKernelInterface::MAIN_REQUEST
        );
        $listener = new FirewallStrategyListener(new Firewall(), new SessionManager());
        $listener->onKernelController($event);
    }
}
