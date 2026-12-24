<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @copyright 2003-2014 by the INDEPNET Development Team.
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

namespace tests\units\Glpi\Api\HL\Controller;

use Entity;
use Glpi\Api\HL\Controller\CoreController;
use Glpi\Api\HL\Middleware\CookieAuthMiddleware;
use Glpi\Api\HL\Middleware\MiddlewareInput;
use Glpi\Api\HL\Route;
use Glpi\Api\HL\RoutePath;
use Glpi\Form\ApiFormSession;
use Glpi\Form\Category;
use Glpi\Form\Form;
use Glpi\Form\QuestionType\QuestionTypeShortText;
use Glpi\Http\Request;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use Glpi\Tests\HLAPITestCase;
use Glpi\UI\IllustrationManager;
use KnowbaseItem;
use PHPUnit\Framework\Attributes\TestWith;
use Session;

use function Safe\copy;
use function Safe\file_get_contents;
use function Safe\session_start;
use function Safe\session_write_close;
use function Safe\unlink;

class HelpdeskControllerTest extends HLAPITestCase
{
    use FormTesterTrait;

    public function testGetMyServiceCatalogInfo(): void
    {
        $this->login();
        $this->api->call(new Request('GET', '/Helpdesk/TilesInfo/My'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertEquals('How can we help you?', $content['helpdesk_home_title']);
                    $this->assertTrue($content['helpdesk_home_search_enabled']);
                    $this->assertGreaterThanOrEqual(2, count(array_filter($content['tiles'], static fn($t) => $t['_tile_type'] === 'FormTile')));
                    $this->assertGreaterThanOrEqual(4, count(array_filter($content['tiles'], static fn($t) => $t['_tile_type'] === 'GLPIPageTile')));
                });
        });
    }

    public function testCatalogIsBrowsedLevelByLevel(): void
    {
        $category = $this->createItem(Category::class, ['name' => 'With form']);
        $faq_category = $this->createItem(Category::class, ['name' => 'With FAQ only']);
        $form = $this->createVisibleForm('Categorized form', $category->getID());
        $this->createItem(KnowbaseItem::class, [
            'name' => 'Article', 'answer' => 'Answer', 'is_faq' => 1,
            'show_in_service_catalog' => 1, 'forms_categories_id' => $faq_category->getID(),
            'entities_id' => 0, 'is_recursive' => 1,
        ]);

        $this->login('post-only', 'postonly');
        $this->api->call(new Request('GET', '/Helpdesk/Catalog/My'), function ($call) {
            $call->response->isOK()->jsonContent(function ($content) {
                $titles = array_column($content['items'], 'title');
                $this->assertContains('With form', $titles);
                $this->assertNotContains('With FAQ only', $titles);
                $this->assertNotContains('Categorized form', $titles);
                $this->assertCount($content['total'], $content['items']);
                $this->assertSame([], $content['path']);
            });
        });

        $request = new Request('GET', '/Helpdesk/Catalog/My');
        $request->setParameter('category', $category->getID());
        $this->api->call($request, function ($call) use ($category, $form) {
            $call->response->isOK()->jsonContent(function ($content) use ($category, $form) {
                $this->assertSame([$form->getID()], array_column($content['items'], 'form_id'));
                $this->assertSame([$category->getID()], array_column($content['path'], 'id'));
            });
        });
    }

    public function testPageOutOfRangeIsEmpty(): void
    {
        $this->login('post-only', 'postonly');
        $request = new Request('GET', '/Helpdesk/Catalog/My');
        $request->setParameter('page', PHP_INT_MAX);
        $this->api->call($request, function ($call) {
            $call->response->isOK()->jsonContent(function ($content) {
                $this->assertSame([], $content['items']);
            });
        });
    }

    public function testUnknownCategoryIsNotFound(): void
    {
        $this->login('post-only', 'postonly');
        $request = new Request('GET', '/Helpdesk/Catalog/My');
        $request->setParameter('category', 999999);
        $this->api->call($request, fn($call) => $call->response->isNotFoundError());
    }

    public function testNameOfACategoryWithoutAccessibleContentIsNotDisclosed(): void
    {
        $parent = $this->createItem(Category::class, ['name' => 'Secret parent']);
        $category = $this->createItem(Category::class, [
            'name' => 'Secret', 'forms_categories_id' => $parent->getID(),
        ]);
        $builder = new FormBuilder('Other entity');
        $builder->setEntitiesId(getItemByTypeName(Entity::class, '_test_child_2', true));
        $builder->setCategory($category->getID());
        $this->createForm($builder);

        $this->login('post-only', 'postonly');
        foreach ([$parent, $category] as $hidden) {
            $request = new Request('GET', '/Helpdesk/Catalog/My', [
                'GLPI-Entity' => (string) getItemByTypeName(Entity::class, '_test_child_1', true),
            ]);
            $request->setParameter('category', $hidden->getID());
            $this->api->call($request, fn($call) => $call->response->isNotFoundError());
        }
    }

    public function testFormSessionCannotAuthorizeAnOAuthClient(): void
    {
        $_SESSION['glpi_api_form'] = ['expires_at' => time() + 60];
        $_SESSION['glpiID'] = getItemByTypeName('User', 'post-only', true);
        $input = new MiddlewareInput(new Request('GET', '/authorize'), new RoutePath(CoreController::class, 'authorize', '/authorize', ['GET'], 1, Route::SECURITY_NONE), null);
        $is_refused = false;
        session_write_close();
        session_start();

        (new CookieAuthMiddleware())->process($input, function () use (&$is_refused): void {
            $is_refused = true;
        });

        $this->assertTrue($is_refused);
        $this->assertFalse(Session::getLoginUserID());

        session_write_close();
        session_start();
        $this->assertFalse(ApiFormSession::isActive(), 'The stored session would refuse the login page.');
    }

    public function testNativeIllustrationIsAStandaloneSvg(): void
    {
        $this->login('post-only', 'postonly');
        $this->api->call(new Request('GET', '/Helpdesk/Illustration/browse-kb'), function ($call) {
            $call->response->isOK()->content(function ($content) {
                $this->assertNotFalse(simplexml_load_string($content));
                $this->assertStringStartsWith('<svg', $content);
                $this->assertStringNotContainsString('var(', $content);
            });
        });
    }

    public function testCustomIllustrationIsReturnedWithItsOwnType(): void
    {
        $source = FIXTURE_DIR . '/uploads/foo.png';
        $illustration_id = uniqid('illustration_', true) . '.png';
        $uploaded_file = GLPI_TMP_DIR . '/' . $illustration_id;
        copy($source, $uploaded_file);
        $manager = new IllustrationManager();
        $manager->saveCustomIllustration($illustration_id, $uploaded_file);

        try {
            $this->login('post-only', 'postonly');
            $this->api->call(
                new Request('GET', "/Helpdesk/Illustration/custom:$illustration_id"),
                function ($call) use ($source) {
                    $call->response
                        ->isOK()
                        ->headers(fn(array $headers) => $this->assertSame('image/png', $headers['Content-Type']))
                        ->content(fn(string $content) => $this->assertSame(file_get_contents($source), $content));
                }
            );
        } finally {
            unlink((string) $manager->getCustomIllustrationFile($illustration_id));
        }
    }

    #[TestWith(['unknown-icon'])]
    #[TestWith(['custom:unknown.png'])]
    #[TestWith(['custom:..'])]
    public function testUnknownIllustrationIsNotFound(string $illustration): void
    {
        $this->login('post-only', 'postonly');
        $this->api->call(
            new Request('GET', "/Helpdesk/Illustration/$illustration"),
            fn($call) => $call->response->isNotFoundError()
        );
    }

    public function testFormSessionIsOpenedForAnAccessibleForm(): void
    {
        $form = $this->createVisibleForm('Visible form');

        $this->login('post-only', 'postonly');
        $this->api->call(new Request('POST', "/Helpdesk/Form/{$form->getID()}/Session"), function ($call) {
            $call->response->isOK()->jsonContent(function ($content) {
                $this->assertSame('/Form/ApiSession', $content['path']);
                $this->assertSame(64, strlen($content['code']));
                $this->assertNotNull(ApiFormSession::open($content['code']));
            });
        });
    }

    public function testFormSessionIsRefusedForAFormOfAnotherEntity(): void
    {
        $builder = new FormBuilder('Other entity');
        $builder->setEntitiesId(getItemByTypeName(Entity::class, '_test_child_2', true));
        $form = $this->createForm($builder);

        $this->login('post-only', 'postonly');
        $request = new Request('POST', "/Helpdesk/Form/{$form->getID()}/Session", [
            'GLPI-Entity' => (string) getItemByTypeName(Entity::class, '_test_child_1', true),
        ]);
        $this->api->call($request, fn($call) => $call->response->isAccessDenied());
    }

    public function testFormSessionIsRefusedForAnUnknownForm(): void
    {
        $this->login('post-only', 'postonly');
        $this->api->call(
            new Request('POST', '/Helpdesk/Form/999999/Session'),
            fn($call) => $call->response->isNotFoundError()
        );
    }

    public function testFormSessionIsRefusedForTheCentralInterface(): void
    {
        $form = $this->createVisibleForm('Visible form');

        $this->login();
        $this->api->call(
            new Request('POST', "/Helpdesk/Form/{$form->getID()}/Session"),
            fn($call) => $call->response->isAccessDenied()
        );
    }

    #[TestWith(['GLPI-Profile', '4'])]
    #[TestWith(['GLPI-Profile', 'invalid'])]
    #[TestWith(['GLPI-Entity', '999999'])]
    public function testRefusedContextIsNotReplacedByTheDefaultOne(string $header, string $value): void
    {
        $this->login('post-only', 'postonly');
        $this->api->call(
            new Request('GET', '/Helpdesk/Catalog/My', [$header => $value]),
            fn($call) => $call->response->isAccessDenied()
        );
    }

    private function createVisibleForm(string $name, int $categories_id = 0): Form
    {
        $builder = new FormBuilder($name);
        $builder->setEntitiesId(0);
        $builder->setIsRecursive(1);
        $builder->setCategory($categories_id);
        $builder->addQuestion('Name', QuestionTypeShortText::class);

        return $this->createForm($builder);
    }
}
