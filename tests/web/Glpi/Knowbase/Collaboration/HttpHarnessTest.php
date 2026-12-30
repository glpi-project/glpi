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

namespace tests\units\Glpi\Knowbase\Collaboration;

use Glpi\Tests\FrontBaseClass;
use KnowbaseItem;
use KnowbaseItem_Revision;
use Log;
use User;

/**
 * Smoke test of the real HTTP layer for collaboration tests: a request sent to the running test
 * instance sees what the test committed in the database, and the test cleans up after itself.
 *
 * Collaboration routes do not exist yet; the article page stands in for them.
 */
final class HttpHarnessTest extends FrontBaseClass
{
    private const NAME = 'HTTP harness article';

    private int $article_id;

    public function setUp(): void
    {
        parent::setUp();

        $this->article_id = (int) (new KnowbaseItem())->add([
            'name'     => self::NAME,
            'answer'   => '<p>HTTP harness</p>',
            'users_id' => getItemByTypeName(User::class, TU_USER, true),
        ]);
        $this->assertGreaterThan(0, $this->article_id);

        $this->addToCleanup(KnowbaseItem_Revision::class, ['knowbaseitems_id' => $this->article_id]);
        $this->addToCleanup(Log::class, ['itemtype' => KnowbaseItem::class, 'items_id' => $this->article_id]);
        $this->addToCleanup(KnowbaseItem::class, ['id' => $this->article_id]);
    }

    private function articleUrl(): string
    {
        return $this->base_uri . 'front/knowbaseitem.form.php?id=' . $this->article_id;
    }

    public function testTheRunningInstanceSeesTheCommittedFixture(): void
    {
        $this->logIn();

        $crawler = $this->http_client->request('GET', $this->articleUrl());

        $this->assertSame(200, $this->http_client->getInternalResponse()->getStatusCode());
        $this->assertStringContainsString(self::NAME, $crawler->html());
    }

    public function testARequestWithoutSessionDoesNotSeeTheArticle(): void
    {
        $crawler = $this->http_client->request('GET', $this->articleUrl());

        $this->assertStringNotContainsString(self::NAME, $crawler->html());
    }

    public function testTheFixtureIsRemovedAfterTheTest(): void
    {
        $this->assertSame(1, countElementsInTable(KnowbaseItem::getTable(), ['name' => self::NAME]));
    }
}
