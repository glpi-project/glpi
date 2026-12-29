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

use Computer;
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

class GetMapPointAjaxTest extends DbTestCase
{
    private const NOT_FOUND_RESPONSE = [
        'success' => false,
        'message' => 'Element seems not geolocalized or cannot be found',
    ];

    /**
     * @return array<string, mixed>
     */
    private function callGetMapPointAjax(string $itemtype, int $items_id): array
    {
        $_POST['itemtype'] = $itemtype;
        $_POST['items_id'] = $items_id;

        // isCommandLine() makes Session::canViewAllEntities() true under PHPUnit
        $GLOBALS['GLPI_IS_COMMAND_LINE'] = false;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/getMapPoint.php';
            $output = ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            unset($_POST['itemtype'], $_POST['items_id'], $GLOBALS['GLPI_IS_COMMAND_LINE']);
        }

        return json_decode($output, true);
    }

    private function createSharedLocation(): Location
    {
        return $this->createItem(Location::class, [
            'name'         => 'Shared location',
            'entities_id'  => $this->getTestRootEntity(true),
            'is_recursive' => 1,
            'latitude'     => '48.85',
            'longitude'    => '2.35',
        ]);
    }

    private function createComputerInSecondChildEntity(int $locations_id): Computer
    {
        return $this->createItem(Computer::class, [
            'name'         => 'Located computer',
            'entities_id'  => getItemByTypeName('Entity', '_test_child_2', true),
            'locations_id' => $locations_id,
        ]);
    }

    public function testLocationCoordinatesAreReturned(): void
    {
        $this->login();
        $location = $this->createSharedLocation();

        $this->assertSame(
            ['lat' => 48.85, 'lng' => 2.35],
            $this->callGetMapPointAjax(Location::class, $location->getID())
        );
    }

    public function testVisibleItemCoordinatesAreReturned(): void
    {
        $this->login();
        $computer = $this->createComputerInSecondChildEntity($this->createSharedLocation()->getID());
        $this->setEntity('_test_child_2', false);

        $this->assertSame(
            ['lat' => 48.85, 'lng' => 2.35],
            $this->callGetMapPointAjax(Computer::class, $computer->getID())
        );
    }

    public function testItemFromAnotherEntityIsReportedAsNotFound(): void
    {
        $this->login();
        $location = $this->createSharedLocation();
        $computer = $this->createComputerInSecondChildEntity($location->getID());
        $this->setEntity('_test_child_1', false);

        $this->assertSame(
            ['lat' => 48.85, 'lng' => 2.35],
            $this->callGetMapPointAjax(Location::class, $location->getID())
        );
        $this->assertSame(
            self::NOT_FOUND_RESPONSE,
            $this->callGetMapPointAjax(Computer::class, $computer->getID())
        );
    }

    public function testItemWithoutReadRightIsReportedAsNotFound(): void
    {
        $this->login();
        $computer = $this->createComputerInSecondChildEntity($this->createSharedLocation()->getID());
        $this->login('post-only', 'postonly');

        $this->assertSame(
            self::NOT_FOUND_RESPONSE,
            $this->callGetMapPointAjax(Computer::class, $computer->getID())
        );
    }

    #[TestWith([Computer::class, 999999999])]
    #[TestWith([User::class, 999999999])]
    #[TestWith([stdClass::class, 1])]
    #[TestWith(['NotAnItemtype', 1])]
    public function testUnknownItemIsReportedAsNotFound(string $itemtype, int $items_id): void
    {
        $this->login();

        $this->assertSame(
            self::NOT_FOUND_RESPONSE,
            $this->callGetMapPointAjax($itemtype, $items_id)
        );
    }
}
