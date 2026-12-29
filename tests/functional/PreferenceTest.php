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

namespace tests\units;

use Glpi\Plugin\HookManager;
use Glpi\Plugin\Hooks;
use Glpi\Tests\DbTestCase;
use Preference;

class PreferenceTest extends DbTestCase
{
    public function testFilterUpdateInput(): void
    {
        $allowed = [
            'id'             => 2,
            'update'         => 1,
            'realname'       => 'Doe',
            'firstname'      => 'John',
            'phone'          => '0123456789',
            '_useremails'    => [-1 => 'john@example.org'],
            '_default_email' => -1,
            '_blank_picture' => 1,
            'language'       => 'fr_FR',
            'timezone'       => 'Europe/Paris',
            'list_limit'     => 50,
            'priority_1'     => '#ff0000',
        ];
        $forbidden = [
            'name'            => 'admin',
            'groups_id'       => 1,
            '_ldap_rules'     => ['groups_id' => [1]],
            '_groups'         => [1],
            'end_date'        => '',
            'begin_date'      => '',
            'is_active'       => 1,
            '2fa_unenforced'  => 1,
            'authtype'        => 1,
            'auths_id'        => 1,
            'password'        => 'secret',
            'personal_token'  => 'token',
            '_profiles_id'    => 4,
            '_entities_id'    => 0,
        ];

        $this->assertSame($allowed, Preference::filterUpdateInput($allowed + $forbidden));
    }

    public function testFilterUpdateInputWithPluginFields(): void
    {
        $input = [
            'id'                     => 2,
            'realname'               => 'Doe',
            'plugin_tester_myfield'  => 'value',
            'plugin_tester_another'  => 'value',
            'groups_id'              => 1,
        ];

        // Fields added by plugins to the user form are dropped unless a plugin allows them
        $this->assertSame(['id' => 2, 'realname' => 'Doe'], Preference::filterUpdateInput($input));

        $hook_manager = new HookManager('tester');
        $hook_manager->registerFunctionalHook(Hooks::USER_PREFERENCE_ALLOWED_FIELDS, function (array $params) {
            $this->assertSame('value', $params['input']['plugin_tester_myfield']);
            $params['allowed_fields'][] = 'plugin_tester_myfield';
            return $params;
        });

        $this->assertSame(
            ['id' => 2, 'realname' => 'Doe', 'plugin_tester_myfield' => 'value'],
            Preference::filterUpdateInput($input)
        );
    }
}
