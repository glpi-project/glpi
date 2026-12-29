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

namespace tests\units\Glpi\Api\HL\Controller;

use Budget;
use Entity;
use Entity_KnowbaseItem;
use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;
use Group;
use Group_KnowbaseItem;
use Group_User;
use KnowbaseItem;
use KnowbaseItem_Profile;
use KnowbaseItem_User;
use KnowbaseItemTranslation;
use PHPUnit\Framework\Attributes\DataProvider;
use Profile;
use Project;
use Ticket;
use User;

class KnowbaseControllerTest extends HLAPITestCase
{
    public function testCreateGetUpdateDelete()
    {
        $this->api->autoTestCRUD('/Knowledgebase/Article');
    }

    public function testCreateGetUpdateDeleteCategory()
    {
        $this->api->autoTestCRUD('/Knowledgebase/Category');
    }

    public function testCreateGetUpdateDeleteComment()
    {
        $article_id = getItemByTypeName(KnowbaseItem::class, '_knowbaseitem02', true);
        $this->api->autoTestCRUD('/Knowledgebase/Article/' . $article_id . '/Comment', [
            'language' => 'en_US',
            'user' => 2,
            'comment' => 'This is a comment on knowbase article',
        ], [
            'language' => 'en_US',
            'user' => 2,
            'comment' => 'This is an updated comment on knowbase article',
        ]);
    }

    public function testSearchAndGetRevision()
    {
        // revision creation is done automatically on article update and no deletions are possible

        $this->loginWeb();
        // Create an article

        $kbi = $this->createItem(KnowbaseItem::class, [
            'name' => '_knowbaseitem_revision_test',
            'answer' => 'Initial content',
        ]);
        // update the content to create a revision
        $this->assertTrue($kbi->update([
            'id' => $kbi->getID(),
            'answer' => 'Updated content',
        ]));
        $this->assertTrue($kbi->update([
            'id' => $kbi->getID(),
            'answer' => 'Updated content 2',
        ]));

        $this->login();

        $last_revision_id = null;
        $this->api->call(new Request('GET', '/Knowledgebase/Article/' . $kbi->getID() . '/Revision'), function ($call) use (&$last_revision_id) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use (&$last_revision_id) {
                    $this->assertCount(2, $content);
                    $last_revision_id = $content[count($content) - 1]['revision'];
                });
        });
        // Get last revision
        $this->api->call(new Request('GET', '/Knowledgebase/Article/' . $kbi->getID() . '/Revision/' . $last_revision_id), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertEquals('Updated content', $content['content']);
                });
        });

        // make a translation and test revisions there
        $trans = $this->createItem(KnowbaseItemTranslation::class, [
            'knowbaseitems_id' => $kbi->getID(),
            'language' => 'fr_FR',
            'name' => 'Traduction française',
            'answer' => 'Contenu initial',
        ]);
        // update the content to create a revision
        $this->assertTrue($trans->update([
            'id' => $trans->getID(),
            'answer' => 'Contenu mis à jour',
        ]));
        $this->assertTrue($trans->update([
            'id' => $trans->getID(),
            'answer' => 'Contenu mis à jour 2',
        ]));

        $last_revision_id = null;
        $this->api->call(new Request('GET', '/Knowledgebase/Article/' . $kbi->getID() . '/fr_FR/Revision'), function ($call) use (&$last_revision_id) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use (&$last_revision_id) {
                    $this->assertCount(2, $content);
                    $last_revision_id = $content[count($content) - 1]['revision'];
                });
        });
        // Get last revision
        $this->api->call(new Request('GET', '/Knowledgebase/Article/' . $kbi->getID() . '/fr_FR/Revision/' . $last_revision_id), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertEquals('Contenu mis à jour', $content['content']);
                });
        });
    }

    public function testCRUDKBArticleLink()
    {
        $this->loginWeb();
        $computers_id = getItemByTypeName(\Computer::class, '_test_pc01', true);
        $article_id = $this->createItem(KnowbaseItem::class, [
            'name' => 'test_kb_article_link',
            'entities_id' => $this->getTestRootEntity(true),
        ])->getID();
        $budget_id = getItemByTypeName(Budget::class, '_budget01', true);
        $ticket_id = getItemByTypeName(Ticket::class, '_ticket01', true);
        $entity_id = $this->getTestRootEntity(true);
        $project_id = getItemByTypeName(Project::class, '_project01', true);

        $this->login();

        $this->api->autoTestCRUD('/Assets/Computer/' . $computers_id . '/KBArticle', [
            'kbarticle' => $article_id,
        ], [
            'date_creation' => '2026-03-01T10:00:00+00:00',
        ]);

        $this->api->autoTestCRUD('/Management/Budget/' . $budget_id . '/KBArticle', [
            'kbarticle' => $article_id,
        ], [
            'date_creation' => '2026-03-01T10:00:00+00:00',
        ]);

        $this->api->autoTestCRUD('/Assistance/Ticket/' . $ticket_id . '/KBArticle', [
            'kbarticle' => $article_id,
        ], [
            'date_creation' => '2026-03-01T10:00:00+00:00',
        ]);

        $this->api->autoTestCRUD('/Administration/Entity/' . $entity_id . '/KBArticle', [
            'kbarticle' => $article_id,
        ], [
            'date_creation' => '2026-03-01T10:00:00+00:00',
        ]);

        $this->api->autoTestCRUD('/Project/Project/' . $project_id . '/KBArticle', [
            'kbarticle' => $article_id,
        ], [
            'date_creation' => '2026-03-01T10:00:00+00:00',
        ]);
    }

    /**
     * @return iterable<string, array{article_entity: string, is_recursive: bool, shared_with: string, is_visible: bool}>
     */
    public static function articleVisibilityProvider(): iterable
    {
        $placements = [
            'parent entity, not recursive' => ['_test_root_entity', false],
            'parent entity, recursive'     => ['_test_root_entity', true],
            'user entity'                  => ['_test_child_1', false],
        ];
        $expected_visibility = [
            'entity'       => true,
            'user'         => true,
            'group'        => true,
            'profile'      => true,
            'author'       => true,
            'admin'        => true,
            'other_entity' => false,
            'nobody'       => false,
        ];

        foreach ($placements as $placement => [$article_entity, $is_recursive]) {
            foreach ($expected_visibility as $shared_with => $is_visible) {
                yield "$placement, $shared_with" => [
                    'article_entity' => $article_entity,
                    'is_recursive'   => $is_recursive,
                    'shared_with'    => $shared_with,
                    'is_visible'     => $is_visible,
                ];
            }
        }
    }

    #[DataProvider('articleVisibilityProvider')]
    public function testArticleVisibilityMatchesCore(
        string $article_entity,
        bool $is_recursive,
        string $shared_with,
        bool $is_visible
    ): void {
        $this->loginWeb();

        $child_entity_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $technician_profile_id = getItemByTypeName(Profile::class, 'Technician', true);
        $user_name = $this->getUniqueString();
        $user_id = $this->createItem(User::class, [
            'name'          => $user_name,
            'password'      => 'Kb-Reader-Passw0rd',
            'password2'     => 'Kb-Reader-Passw0rd',
            '_profiles_id'  => $technician_profile_id,
            '_entities_id'  => $child_entity_id,
            '_is_recursive' => 0,
        ], ['password', 'password2'])->getID();
        $group_id = $this->createItem(Group::class, [
            'name'        => $this->getUniqueString(),
            'entities_id' => $child_entity_id,
        ])->getID();
        $this->createItem(Group_User::class, ['groups_id' => $group_id, 'users_id' => $user_id]);

        $article_id = $this->createItem(KnowbaseItem::class, [
            'name'         => $this->getUniqueString(),
            'answer'       => 'Shared article content',
            'entities_id'  => getItemByTypeName(Entity::class, $article_entity, true),
            'is_recursive' => (int) $is_recursive,
            'users_id'     => $shared_with === 'author' ? $user_id : getItemByTypeName(User::class, TU_USER, true),
        ])->getID();

        $target_entity = ['entities_id' => $child_entity_id, 'is_recursive' => 0];
        match ($shared_with) {
            'entity'       => $this->createItem(Entity_KnowbaseItem::class, ['knowbaseitems_id' => $article_id] + $target_entity),
            'user'         => $this->createItem(KnowbaseItem_User::class, ['knowbaseitems_id' => $article_id, 'users_id' => $user_id]),
            'group'        => $this->createItem(Group_KnowbaseItem::class, ['knowbaseitems_id' => $article_id, 'groups_id' => $group_id] + $target_entity),
            'profile'      => $this->createItem(KnowbaseItem_Profile::class, ['knowbaseitems_id' => $article_id, 'profiles_id' => $technician_profile_id] + $target_entity),
            'admin'        => $this->addRightToProfile('Technician', KnowbaseItem::$rightname, KnowbaseItem::KNOWBASEADMIN),
            'other_entity' => $this->createItem(Entity_KnowbaseItem::class, [
                'knowbaseitems_id' => $article_id,
                'entities_id'      => getItemByTypeName(Entity::class, '_test_child_2', true),
                'is_recursive'     => 0,
            ]),
            'author', 'nobody' => null,
        };

        $this->loginWeb($user_name, 'Kb-Reader-Passw0rd');
        $this->assertSame($is_visible, (new KnowbaseItem())->can($article_id, READ));

        $this->login($user_name, 'Kb-Reader-Passw0rd');

        $this->api->call(new Request('GET', '/Knowledgebase/Article/' . $article_id), function ($call) use ($is_visible) {
            $is_visible ? $call->response->isOK() : $call->response->isNotFoundError();
        });

        $expected_ids = $is_visible ? [$article_id] : [];
        $search_request = new Request('GET', '/Knowledgebase/Article');
        $search_request->setParameter('filter', 'id==' . $article_id);
        $this->api->call($search_request, function ($call) use ($expected_ids) {
            $call->response
                ->isOK()
                ->jsonContent(fn($content) => $this->assertSame($expected_ids, array_column($content, 'id')));
        });

        $this->graphql->call('query { KBArticle(id: ' . $article_id . ') { id } }', function ($call) use ($expected_ids) {
            $call->response
                ->isOK()
                ->data('KBArticle', fn($articles) => $this->assertSame($expected_ids, array_column($articles, 'id')));
        });
    }
}
