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

namespace tests\units\Glpi\Controller;

use Config;
use Glpi\Controller\GenericListController;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Tests\DbTestCase;
use Log;
use PHPUnit\Framework\Attributes\DataProvider;
use State;
use Symfony\Component\HttpFoundation\Request;

class GenericListControllerTest extends DbTestCase
{
    public static function excludedItemtypesProvider(): iterable
    {
        yield [Log::class];
        yield [Config::class];
    }

    #[DataProvider('excludedItemtypesProvider')]
    public function testExcludedItemtypesHaveNoListPage(string $class): void
    {
        $this->login();
        $this->assertTrue($class::canView());

        $this->expectException(NotFoundHttpException::class);
        (new GenericListController())(new Request(attributes: ['class' => $class]));
    }

    public function testValidItemtypeHasListPage(): void
    {
        $this->login();
        $state = $this->createItem(State::class, [
            'name'        => 'Status listed by the generic controller',
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);

        $response = (new GenericListController())(new Request(attributes: ['class' => State::class]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString($state->fields['name'], (string) $response->getContent());
    }
}
