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

use AllAssets;
use CommonDBTM;
use Contract;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Tests\DbTestCase;
use Location;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;
use Throwable;
use User;

use function Safe\json_decode;
use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class SearchMapAjaxTest extends DbTestCase
{
    private function callMapAjax(mixed $itemtype, mixed $params = []): string
    {
        $_POST['itemtype'] = $itemtype;
        $_POST['params']   = $params;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/map.php';
            return ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            unset($_POST['itemtype'], $_POST['params']);
        }
    }

    #[TestWith([User::class])]
    #[TestWith([Contract::class])]
    #[TestWith([AllAssets::class])]
    public function testSelfServiceCannotQueryForbiddenItemtypes(string $itemtype): void
    {
        $this->login('post-only', 'postonly');

        $this->expectException(AccessDeniedHttpException::class);
        $this->callMapAjax($itemtype, ['as_map' => 1]);
    }

    #[TestWith([stdClass::class, []])]
    #[TestWith([CommonDBTM::class, []])]
    #[TestWith([Contract::class, []])]
    #[TestWith([Location::class, 'not-an-array'])]
    public function testInvalidOrNonLocatableItemtypeIsRejected(string $itemtype, mixed $params): void
    {
        $this->login();

        $this->expectException(BadRequestHttpException::class);
        $this->callMapAjax($itemtype, $params);
    }

    public function testAuthorizedLocatableItemtypeSucceeds(): void
    {
        $this->login();

        $output = $this->callMapAjax(Location::class, ['as_map' => 1]);
        $decoded = json_decode($output, true);

        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('points', $decoded);
    }
}
