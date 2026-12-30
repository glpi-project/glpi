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

use Entity;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Tests\DbTestCase;
use PendingReason;
use Throwable;

use function Safe\json_decode;
use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class PendingReasonAjaxTest extends DbTestCase
{
    private function createPendingReason(): PendingReason
    {
        $this->login();

        return $this->createItem(PendingReason::class, [
            'name'                        => __FUNCTION__ . $this->getUniqueInteger(),
            'entities_id'                 => getItemByTypeName(Entity::class, '_test_child_1', true),
            'is_recursive'                => 0,
            'followup_frequency'          => WEEK_TIMESTAMP,
            'followups_before_resolution' => 2,
        ]);
    }

    private function callPendingReasonAjax(int $pendingreasons_id): string
    {
        $_REQUEST['pendingreasons_id'] = $pendingreasons_id;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/pendingreason.php';
            return ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            unset($_REQUEST['pendingreasons_id']);
        }
    }

    public function testUserWithoutPendingReasonRightIsDenied(): void
    {
        $pending_reason = $this->createPendingReason();

        // Observer profile has no `pendingreason` right by default.
        $this->login('normal', 'normal');

        $this->expectException(AccessDeniedHttpException::class);
        $this->callPendingReasonAjax($pending_reason->getID());
    }

    public function testUserOutsidePendingReasonEntityIsDenied(): void
    {
        $pending_reason = $this->createPendingReason();

        // The user has the `pendingreason` READ right, but the pending reason
        // belongs to a sibling entity and is not recursive.
        $this->login();
        $this->setEntity('_test_child_2', false);

        $this->expectException(AccessDeniedHttpException::class);
        $this->callPendingReasonAjax($pending_reason->getID());
    }

    public function testAuthorizedUserCanReadPendingReason(): void
    {
        $pending_reason = $this->createPendingReason();

        $this->login();
        $this->setEntity('_test_child_1', false);

        $output  = $this->callPendingReasonAjax($pending_reason->getID());
        $decoded = json_decode($output, true);

        $this->assertSame(WEEK_TIMESTAMP, $decoded['followup_frequency']);
        $this->assertSame(2, $decoded['followups_before_resolution']);
    }
}
