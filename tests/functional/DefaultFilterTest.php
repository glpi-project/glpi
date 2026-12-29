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

use Glpi\Search\Input\QueryBuilder;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Search;
use Symfony\Component\DomCrawler\Crawler;

class DefaultFilterTest extends DbTestCase
{
    private function createDefaultFilterWithCriteria(bool $is_active): \DefaultFilter
    {
        $filter = $this->createItem(\DefaultFilter::class, [
            'name'      => 'Test filter',
            'itemtype'  => \Ticket::class,
            'is_active' => (int) $is_active,
        ]);

        $filter->saveFilter([
            ['link' => 'AND', 'field' => 12, 'searchtype' => 'equals', 'value' => 'notold'],
        ]);

        return $filter;
    }

    public function testGetSearchCriteriaReturnsNullWhenNoFilter(): void
    {
        $this->assertNull(\DefaultFilter::getSearchCriteria(\Ticket::class));
    }

    public function testGetSearchCriteriaReturnsDataWhenActive(): void
    {
        $this->createDefaultFilterWithCriteria(true);

        $result = \DefaultFilter::getSearchCriteria(\Ticket::class);

        $this->assertNotNull($result);
        $this->assertArrayHasKey('search_criteria', $result);
        $this->assertSame('AND', $result['search_criteria']['link']);
        $this->assertNotEmpty($result['search_criteria']['criteria']);
    }

    public function testGetSearchCriteriaReturnsNullWhenInactive(): void
    {
        $this->createDefaultFilterWithCriteria(false);

        $this->assertNull(\DefaultFilter::getSearchCriteria(\Ticket::class));
    }

    private function createActiveFilterWithoutCriteria(): \DefaultFilter
    {
        return $this->createItem(\DefaultFilter::class, [
            'name'      => 'Test filter without criteria',
            'itemtype'  => \Ticket::class,
            'is_active' => 1,
        ]);
    }

    // Verify if a filter exists where no criteria are saved
    public function testGetSearchCriteriaReturnsNullWhenActiveWithoutCriteria(): void
    {
        $this->createActiveFilterWithoutCriteria();

        $this->assertNull(\DefaultFilter::getSearchCriteria(\Ticket::class));
    }

    public static function searchFormKeepsDisabledDefaultFilterProvider(): iterable
    {
        yield 'default filter enabled' => [
            'nodefault'          => false,
            'expected_hidden'    => 0,
            'expected_checked'   => 1,
        ];

        yield 'default filter disabled' => [
            'nodefault'          => true,
            'expected_hidden'    => 1,
            'expected_checked'   => 0,
        ];
    }

    #[DataProvider('searchFormKeepsDisabledDefaultFilterProvider')]
    public function testSearchFormKeepsDisabledDefaultFilter(
        bool $nodefault,
        int $expected_hidden,
        int $expected_checked
    ): void {
        $this->login();
        $this->createDefaultFilterWithCriteria(true);

        $input = [
            'criteria' => [
                ['link' => 'AND', 'field' => 12, 'searchtype' => 'equals', 'value' => 'old'],
            ],
        ];
        if ($nodefault) {
            $input['nodefault'] = 1;
        }
        $params = Search::manageParams(\Ticket::class, $input, false);

        ob_start();
        QueryBuilder::showGenericSearch(\Ticket::class, $params);
        $crawler = new Crawler(ob_get_clean());

        // The disabled state must be submitted back with the search form,
        // otherwise the default filter is applied again on the next search
        $this->assertCount($expected_hidden, $crawler->filter('form input[type="hidden"][name="nodefault"][value="1"]'));
        $this->assertCount($expected_checked, $crawler->filter('input.default-filter[checked]'));
    }
}
