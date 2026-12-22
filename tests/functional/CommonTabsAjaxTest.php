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

namespace tests\units;

use Config;
use DisplayPreference;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\RedirectException;
use Glpi\Exception\SessionExpiredException;
use Glpi\Inventory\Conf;
use Glpi\Security\ReAuth\ReAuthManager;
use Glpi\Tests\DbTestCase;
use GLPIKey;
use PHPUnit\Framework\Attributes\TestWith;
use Session;

class CommonTabsAjaxTest extends DbTestCase
{
    /**
     * User with update config right can see the password
     * And the opposite
     */
    #[TestWith(['glpi', true])]
    #[TestWith(['post-only', false])]
    public function testInventoryConfigurationTabRequiresRight(string $login, bool $expected_visible): void
    {
        // --- arrange ---
        $this->login();
        $password = $this->storeInventoryBasicAuthPassword();
        $this->login($login);
        ReAuthManager::getInstance()->authenticate();
        assert((bool) Session::haveRight(Conf::$rightname, Conf::UPDATECONFIG) === $expected_visible, 'the user must hold the inventory configuration update right exactly when it is expected to see the password');

        // --- act ---
        $output = $this->renderTab([
            '_itemtype' => Conf::class,
            '_glpi_tab' => Conf::class . '$1',
            '_target'   => '/front/inventory.conf.php',
        ]);

        // --- assert ---
        $this->assertSame($expected_visible, str_contains($output, $password), $expected_visible ? 'the inventory password must be rendered for a user with the inventory configuration update right' : 'the inventory password must not be rendered for a user without the inventory configuration update right');
    }

    /**
     * Anonymous visitor of the public FAQ cannot see the password
     * And a logged-in user with update config right can
     */
    #[TestWith(['glpi', true])]
    #[TestWith([null, false])]
    public function testInventoryConfigurationTabRequiresLoginWithPublicFaq(?string $login, bool $expected_visible): void
    {
        global $CFG_GLPI;

        // --- arrange ---
        $this->login();
        $password = $this->storeInventoryBasicAuthPassword();
        if ($login === null) {
            $this->resetSession();
            assert(Session::getLoginUserID() === false, 'the visitor must be anonymous, with no logged-in user');
        } else {
            $this->login($login);
            ReAuthManager::getInstance()->authenticate();
            assert(Session::haveRight(Conf::$rightname, Conf::UPDATECONFIG), 'the logged-in user must hold the inventory configuration update right');
        }
        $CFG_GLPI['use_public_faq'] = 1; // restored by GLPITestCase::tearDown()

        // --- act ---
        $output = $this->renderTab([
            '_itemtype' => Conf::class,
            '_glpi_tab' => Conf::class . '$1',
            '_target'   => '/front/helpdesk.faq.php',
        ]);

        // --- assert ---
        $this->assertSame($expected_visible, str_contains($output, $password), $expected_visible ? 'the inventory password must be rendered for a logged-in user with the inventory configuration update right' : 'the inventory password must not be rendered for an anonymous visitor of the public FAQ');
    }

    /**
     * User with display preference right can see the global view form
     * And the opposite
     */
    #[TestWith(['glpi', true])]
    #[TestWith(['post-only', false])]
    public function testDisplayPreferenceGlobalViewTabRequiresRight(string $login, bool $expected_visible): void
    {
        // --- arrange ---
        $this->login($login);
        assert((bool) Session::haveRightsOr(DisplayPreference::$rightname, [DisplayPreference::PERSONAL, DisplayPreference::GENERAL]) === $expected_visible, 'the user must hold a display preference right exactly when it is expected to see the global view form');

        // --- act ---
        $output = $this->renderTab([
            '_itemtype'   => DisplayPreference::class,
            '_glpi_tab'   => DisplayPreference::class . '$1',
            '_target'     => '/front/displaypreference.form.php',
            'displaytype' => \Certificate::class,
        ]);

        // --- assert ---
        // the global view form posts users_id = 0
        $this->assertSame($expected_visible, str_contains($output, 'name="users_id" value="0"'), $expected_visible ? 'the global display preference form must be rendered for a user with a display preference right' : 'the global display preference form must not be rendered for a user without a display preference right');
    }

    /**
     * Store an inventory basic auth password and return it.
     */
    private function storeInventoryBasicAuthPassword(): string
    {
        $password = 'S3cr3t-inventory-' . mt_rand();
        // inventory.basic_auth_password is not declared in GLPIKey secured configs, it must be encrypted manually
        Config::setConfigurationValues('inventory', [
            'enabled_inventory'   => 1,
            'auth_required'       => Conf::BASIC_AUTH,
            'basic_auth_login'    => 'inventory-agent',
            'basic_auth_password' => (new GLPIKey())->encrypt($password),
        ]);

        return $password;
    }

    /**
     * Render `ajax/common.tabs.php` and return it.
     *
     * An access denial or a redirection (login, reauthentication) results in an empty output.
     */
    private function renderTab(array $get): string
    {
        $_GET = $get; // restored by GLPITestCase::tearDown()

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/common.tabs.php';
        } catch (AccessDeniedHttpException|RedirectException|SessionExpiredException) {
            ob_end_clean();
            return '';
        }

        return ob_get_clean();
    }
}
