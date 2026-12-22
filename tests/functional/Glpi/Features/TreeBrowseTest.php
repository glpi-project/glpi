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

namespace tests\units\Glpi\Features;

use Document;
use DocumentCategory;
use Glpi\Tests\DbTestCase;
use Search;

/**
 * Test for the {@link \Glpi\Features\TreeBrowse} feature
 */
class TreeBrowseTest extends DbTestCase
{
    public function testSearchResultsCriterionKeepsSearchParameters(): void
    {
        global $DB;

        $this->login();

        $cat_1 = $this->createItem(DocumentCategory::class, ['name' => __FUNCTION__ . '_1']);
        $cat_2 = $this->createItem(DocumentCategory::class, ['name' => __FUNCTION__ . '_2']);

        $entity_id = $this->getTestRootEntity(true);
        $this->createItems(Document::class, [
            ['name' => __FUNCTION__ . '_match', 'entities_id' => $entity_id, 'documentcategories_id' => $cat_1->getID()],
            ['name' => __FUNCTION__ . '_other_1', 'entities_id' => $entity_id, 'documentcategories_id' => $cat_1->getID()],
            ['name' => __FUNCTION__ . '_other_2', 'entities_id' => $entity_id, 'documentcategories_id' => $cat_2->getID()],
        ]);

        // The search query has placeholders, bound to the searched value
        $data = Search::prepareDatasForSearch(Document::class, [
            'criteria' => [
                [
                    'field'      => 1, // name
                    'searchtype' => 'contains',
                    'value'      => __FUNCTION__ . '_match',
                ],
            ],
            'export_all' => true,
        ]);
        Search::constructSQL($data);
        $this->assertNotEmpty($data['sql']['search']->getParams());

        // Documents of the same category as the documents matching the search
        $criterion = $this->callPrivateMethod(
            Document::class,
            'getSearchResultsCriterion',
            $data,
            Document::getTableField('documentcategories_id'),
            'cat_criteria'
        );
        $iterator = $DB->request([
            'SELECT' => 'name',
            'FROM'   => Document::getTable(),
            'WHERE'  => [$criterion],
            'ORDER'  => 'name',
        ]);
        $this->assertSame(
            [__FUNCTION__ . '_match', __FUNCTION__ . '_other_1'],
            array_column(iterator_to_array($iterator, false), 'name')
        );
    }
}
