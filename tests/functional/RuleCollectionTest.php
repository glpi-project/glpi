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

use Glpi\Tests\DbTestCase;
use Html;
use Rule;
use RuleCollection;
use Symfony\Component\DomCrawler\Crawler;

class RuleCollectionTest extends DbTestCase
{
    public function testShowListRulesContainerIdWithNamespacedCollection(): void
    {
        $this->login();

        $this->createItem(NamespacedRuleTest::class, [
            'name'        => 'Namespaced rule',
            'is_active'   => 1,
            'entities_id' => 0,
            'sub_type'    => NamespacedRuleTest::class,
            'match'       => Rule::AND_MATCHING,
        ]);

        $collection = new NamespacedRuleTestCollection();
        ob_start();
        $collection->showListRules('', ['_glpi_tab' => 'RuleCollection$1']);
        $crawler = new Crawler(ob_get_clean());

        $checkall = $crawler->filter('input[data-glpi-check-all]');
        $this->assertCount(1, $checkall);
        $container = $checkall->attr('data-glpi-check-all');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $container);
        $this->assertCount(1, $crawler->filter('#' . $container));
    }

    public function testShowMassiveActionsEscapesContainerSelector(): void
    {
        $output = Html::showMassiveActions([
            'container'      => 'mass\\Foo\\Bar',
            'ontop'          => true,
            'num_displayed'  => 1,
            'display'        => false,
        ]);

        $this->assertStringContainsString("$('#' + CSS.escape('mass\\\\Foo\\\\Bar') + ' [data-glpicore-ma-tags~=common]')", $output);
    }
}

// @codingStandardsIgnoreStart
class NamespacedRuleTest extends Rule {}

// @codingStandardsIgnoreStart
/** @used-by NamespacedRuleTest */
class NamespacedRuleTestCollection extends RuleCollection {}
