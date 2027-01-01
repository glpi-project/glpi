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

namespace tests\units\Glpi\Application\View;

use Glpi\Application\View\TemplateRenderer;
use Glpi\Tests\DbTestCase;
use Group;
use Symfony\Component\DomCrawler\Crawler;

use function Safe\preg_match_all;

class FormHeaderTest extends DbTestCase
{
    public function testExistingItemInModalOpensFormWithHeaderControlsAndNoNestedForm(): void
    {
        $this->login();
        $group = $this->createItem(Group::class, [
            'name'        => 'Modal group',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $previous_get = $_GET;
        $previous_request = $_REQUEST;
        $_GET['_in_modal'] = '1';
        $_REQUEST['_in_modal'] = '1';

        try {
            $html = (new TemplateRenderer())->render('pages/admin/group.html.twig', [
                'item' => $group,
            ]);
        } finally {
            $_GET = $previous_get;
            $_REQUEST = $previous_request;
        }

        $this->assertNoNestedForms($html);

        $crawler = new Crawler($html);
        $this->assertSame(1, $crawler->filter('form#main-form button[name="update"]')->count());
        $this->assertSame(1, $crawler->filter('form#main-form button[name="purge"]')->count());
        $this->assertSame(1, $crawler->filter('form#main-form input[name="is_recursive"][type="checkbox"]')->count());
        $this->assertSame(1, $crawler->filter('form#main-form .main-header')->count());
        $this->assertSame(1, $crawler->filter('form[id^="massaction_"]')->count());
        $this->assertSame(0, $crawler->filter('form#main-form form')->count());

        $container_id = $crawler->filter('form[id^="massaction_"] div[id^="massive_container_"]')->attr('id');
        $this->assertNotNull($container_id);
        $this->assertStringContainsString("appendTo: '#{$container_id}'", $html);
    }

    public function testExistingItemStandaloneHidesHeaderAndOpensForm(): void
    {
        $this->login();
        $group = $this->createItem(Group::class, [
            'name'        => 'Standalone group',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $previous_get = $_GET;
        $previous_request = $_REQUEST;
        unset($_GET['_in_modal'], $_REQUEST['_in_modal']);

        try {
            $html = (new TemplateRenderer())->render('pages/admin/group.html.twig', [
                'item' => $group,
            ]);
        } finally {
            $_GET = $previous_get;
            $_REQUEST = $previous_request;
        }

        $this->assertNoNestedForms($html);

        $crawler = new Crawler($html);
        $this->assertSame(1, $crawler->filter('form#main-form button[name="update"]')->count());
        $this->assertSame(0, $crawler->filter('.main-header')->count());
        $this->assertSame(0, $crawler->filter('form[id^="massaction_"]')->count());
    }

    public function testExistingLegacyFormInModalHasNoNestedForm(): void
    {
        $this->login();
        $group = $this->createItem(Group::class, [
            'name'        => 'Legacy modal group',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $previous_get = $_GET;
        $previous_request = $_REQUEST;
        $_GET['_in_modal'] = '1';
        $_REQUEST['_in_modal'] = '1';

        try {
            $renderer = new TemplateRenderer();
            $html = $renderer->render('components/form/header.html.twig', [
                'item'   => $group,
                'params' => [],
            ]) . $renderer->render('components/form/buttons.html.twig', [
                'item'   => $group,
                'params' => [],
            ]);
        } finally {
            $_GET = $previous_get;
            $_REQUEST = $previous_request;
        }

        $this->assertNoNestedForms($html);

        $crawler = new Crawler($html);
        $this->assertSame(1, $crawler->filter('form#main-form button[name="update"]')->count());
        $this->assertSame(1, $crawler->filter('form#main-form .main-header')->count());
        $this->assertSame(1, $crawler->filter('form[id^="massaction_"]')->count());
    }

    public function testNewItemInModalOpensFormWithHeaderAndNoMassactionForm(): void
    {
        $this->login();
        $group = new Group();
        $group->getEmpty();

        $previous_get = $_GET;
        $previous_request = $_REQUEST;
        $_GET['_in_modal'] = '1';
        $_REQUEST['_in_modal'] = '1';

        try {
            $html = (new TemplateRenderer())->render('pages/admin/group.html.twig', [
                'item' => $group,
            ]);
        } finally {
            $_GET = $previous_get;
            $_REQUEST = $previous_request;
        }

        $this->assertNoNestedForms($html);

        $crawler = new Crawler($html);
        $this->assertSame(1, $crawler->filter('form#main-form button[name="add"]')->count());
        $this->assertSame(1, $crawler->filter('form#main-form .main-header')->count());
        $this->assertSame(0, $crawler->filter('form[id^="massaction_"]')->count());
    }

    public function testHeaderContentStandaloneIncludesMassactionFormByDefault(): void
    {
        $this->login();
        $group = $this->createItem(Group::class, [
            'name'        => 'Navheader group',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $html = (new TemplateRenderer())->render('components/form/header_content.html.twig', [
            'item'         => $group,
            'params'       => [],
            'in_navheader' => true,
        ]);

        $this->assertNoNestedForms($html);

        $crawler = new Crawler($html);
        $this->assertSame(1, $crawler->filter('.main-header')->count());
        $this->assertSame(1, $crawler->filter('form[id^="massaction_"]')->count());
    }

    private function assertNoNestedForms(string $html): void
    {
        preg_match_all('/<\/?form\b/i', $html, $matches);

        $depth = 0;
        foreach ($matches[0] as $tag) {
            if (str_starts_with($tag, '</')) {
                $depth--;
            } else {
                $depth++;
            }
            $this->assertLessThanOrEqual(1, $depth, 'HTML contains nested <form> elements.');
            $this->assertGreaterThanOrEqual(0, $depth, 'HTML contains unmatched </form> closing tag.');
        }

        $this->assertSame(0, $depth, 'HTML contains unclosed <form> element.');
    }
}
