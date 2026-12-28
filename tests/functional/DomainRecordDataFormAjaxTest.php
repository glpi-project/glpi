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

use DomainRecord;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Tests\DbTestCase;
use Throwable;

use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class DomainRecordDataFormAjaxTest extends DbTestCase
{
    /**
     * @param array<string, mixed> $request
     */
    private function callAjax(array $request): string
    {
        $_REQUEST = $request;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/domainrecord_data_form.php';
            return ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            $_REQUEST = [];
        }
    }

    public function testDeniedWithoutDomainRecordCanViewRight(): void
    {
        $this->login();
        $_SESSION['glpiactiveprofile']['domain'] = 0;
        $this->assertFalse(DomainRecord::canView());

        $this->expectException(AccessDeniedHttpException::class);
        $this->callAjax([
            'domainrecordtypes_id' => 1,
            'str_input_id'         => 'qa1',
            'obj_input_id'         => 'qa2',
        ]);
    }

    public function testDeniedForSelfServiceUser(): void
    {
        $this->login('post-only', 'postonly');

        $this->expectException(AccessDeniedHttpException::class);
        $this->callAjax([
            'domainrecordtypes_id' => 1,
            'str_input_id'         => 'qa1',
            'obj_input_id'         => 'qa2',
        ]);
    }

    public function testAuthorizedUserCanRenderForm(): void
    {
        $this->login();
        $this->assertTrue(DomainRecord::canView());

        $output = $this->callAjax([
            'domainrecordtypes_id' => 1,
            'str_input_id'         => 'qa1',
            'obj_input_id'         => 'qa2',
        ]);

        $this->assertStringContainsString('domain_record_data', $output);
    }
}
