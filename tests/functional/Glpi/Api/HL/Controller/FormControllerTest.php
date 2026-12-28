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

use Glpi\Form\AccessControl\ControlType\AllowList;
use Glpi\Form\AccessControl\FormAccessControl;
use Glpi\Form\AnswersSet;
use Glpi\Form\Condition\LogicOperator;
use Glpi\Form\Condition\Type;
use Glpi\Form\Condition\ValueOperator;
use Glpi\Form\Condition\VisibilityStrategy;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\QuestionTypeItemDropdown;
use Glpi\Form\QuestionType\QuestionTypeItemDropdownExtraDataConfig;
use Glpi\Form\QuestionType\QuestionTypeShortText;
use Glpi\Form\Section;
use Glpi\Http\Request;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use Glpi\Tests\HLAPITestCase;
use Group;
use Group_User;
use ITILCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use Profile_User;
use Ramsey\Uuid\Rfc4122\UuidV4;
use Ticket;
use User;

use function Safe\json_encode;

class FormControllerTest extends HLAPITestCase
{
    use FormTesterTrait;

    public function testCRUDForm()
    {
        $this->api->autoTestCRUD('/Form');
    }

    private function createSuperAdminOnlyForm(): int
    {
        global $DB;

        $DB->insert(Form::getTable(), [
            'uuid' => UuidV4::uuid4()->toString(),
            'name' => 'Super-admin only',
            'is_active' => 1,
            'entities_id' => $this->getTestRootEntity(true),
            'render_layout' => 'step_by_step',
            'submit_button_visibility_strategy' => 'always_visible',
            'submit_button_conditions' => '[]',
        ]);
        $form_id = $DB->insertId();
        $section_uuid = UuidV4::uuid4()->toString();
        $DB->insert(Section::getTable(), [
            'uuid' => $section_uuid,
            'forms_forms_id' => $form_id,
            'name' => 'Section 1',
            'conditions' => '[]',
        ]);
        $section_id = $DB->insertId();
        $DB->insert(Question::getTable(), [
            'uuid' => UuidV4::uuid4()->toString(),
            'forms_sections_id' => $section_id,
            'forms_sections_uuid' => $section_uuid,
            'name' => 'Question 1',
            'type' => QuestionTypeShortText::class,
            'visibility_strategy' => 'always_visible',
            'conditions' => '[]',
            'validation_strategy' => 'no_validation',
            'validation_conditions' => '[]',
        ]);
        $DB->insert(FormAccessControl::getTable(), [
            'forms_forms_id' => $form_id,
            'strategy' => AllowList::class,
            'config' => '{"user_ids":[],"group_ids":[],"profile_ids":[4]}',
            'is_active' => 1,
        ]);

        return $form_id;
    }

    private function createEveryoneForm(): int
    {
        global $DB;

        $DB->insert(Form::getTable(), [
            'uuid' => UuidV4::uuid4()->toString(),
            'name' => 'Everyone can view',
            'is_active' => 1,
            'entities_id' => $this->getTestRootEntity(true),
            'render_layout' => 'step_by_step',
            'submit_button_visibility_strategy' => 'always_visible',
            'submit_button_conditions' => '[]',
        ]);
        $form_id = $DB->insertId();
        $section_uuid = UuidV4::uuid4()->toString();
        $DB->insert(Section::getTable(), [
            'uuid' => $section_uuid,
            'forms_forms_id' => $form_id,
            'name' => 'Section 1',
            'conditions' => '[]',
        ]);
        $section_id = $DB->insertId();
        $DB->insert(Question::getTable(), [
            'uuid' => UuidV4::uuid4()->toString(),
            'forms_sections_id' => $section_id,
            'forms_sections_uuid' => $section_uuid,
            'name' => 'Question 1',
            'type' => QuestionTypeShortText::class,
            'visibility_strategy' => 'always_visible',
            'conditions' => '[]',
            'validation_strategy' => 'no_validation',
            'validation_conditions' => '[]',
        ]);
        $DB->insert(FormAccessControl::getTable(), [
            'forms_forms_id' => $form_id,
            'strategy' => AllowList::class,
            'config' => '{"user_ids":["all"],"group_ids":[],"profile_ids":[]}',
            'is_active' => 1,
        ]);

        return $form_id;
    }

    /**
     * Create an active form restricted by an AllowList with the given config.
     */
    private function createAllowListForm(array $config, string $name = 'Allow list form', array $form_fields = []): int
    {
        global $DB;

        $DB->insert(Form::getTable(), $form_fields + [
            'uuid' => UuidV4::uuid4()->toString(),
            'name' => $name,
            'is_active' => 1,
            'entities_id' => $this->getTestRootEntity(true),
            'render_layout' => 'step_by_step',
            'submit_button_visibility_strategy' => 'always_visible',
            'submit_button_conditions' => '[]',
        ]);
        $form_id = $DB->insertId();
        $section_uuid = UuidV4::uuid4()->toString();
        $DB->insert(Section::getTable(), [
            'uuid' => $section_uuid,
            'forms_forms_id' => $form_id,
            'name' => 'Section 1',
            'conditions' => '[]',
        ]);
        $section_id = $DB->insertId();
        $DB->insert(Question::getTable(), [
            'uuid' => UuidV4::uuid4()->toString(),
            'forms_sections_id' => $section_id,
            'forms_sections_uuid' => $section_uuid,
            'name' => 'Question 1',
            'type' => QuestionTypeShortText::class,
            'visibility_strategy' => 'always_visible',
            'conditions' => '[]',
            'validation_strategy' => 'no_validation',
            'validation_conditions' => '[]',
        ]);
        $DB->insert(FormAccessControl::getTable(), [
            'forms_forms_id' => $form_id,
            'strategy' => AllowList::class,
            'config' => json_encode($config + ['user_ids' => [], 'group_ids' => [], 'profile_ids' => []]),
            'is_active' => 1,
        ]);

        return $form_id;
    }

    /**
     * Assert which of the given forms are visible (list + direct access) to the current API user.
     */
    private function assertFormsVisibility(array $visible_ids, array $hidden_ids): void
    {
        $this->api->call(new Request('GET', '/Form'), function ($call) use ($visible_ids, $hidden_ids) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($visible_ids, $hidden_ids) {
                    $form_ids = array_column($content, 'id');
                    foreach ($visible_ids as $id) {
                        $this->assertContains($id, $form_ids);
                    }
                    foreach ($hidden_ids as $id) {
                        $this->assertNotContains($id, $form_ids);
                    }
                });
        });
        foreach ($visible_ids as $id) {
            $this->api->call(new Request('GET', "/Form/{$id}"), function ($call) {
                $call->response->isOK();
            });
        }
        foreach ($hidden_ids as $id) {
            $this->api->call(new Request('GET', "/Form/{$id}"), function ($call) {
                $call->response->isNotFoundError();
            });
        }
    }

    public function testFormAllowListSpecificUser()
    {
        $post_only_id = getItemByTypeName(User::class, 'post-only', true);
        $other_user_id = getItemByTypeName(User::class, 'normal', true);

        $allowed_form = $this->createAllowListForm(['user_ids' => [$post_only_id]], 'Allowed user');
        $denied_form = $this->createAllowListForm(['user_ids' => [$other_user_id]], 'Other user only');

        $this->login('post-only', 'postonly');
        $this->assertFormsVisibility([$allowed_form], [$denied_form]);
    }

    public function testFormAllowListSpecificGroup()
    {
        $post_only_id = getItemByTypeName(User::class, 'post-only', true);
        $entity_id = $this->getTestRootEntity(true);

        $member_group = $this->createItem(Group::class, ['name' => 'Form member group', 'entities_id' => $entity_id]);
        $other_group = $this->createItem(Group::class, ['name' => 'Form other group', 'entities_id' => $entity_id]);
        $this->createItem(Group_User::class, ['groups_id' => $member_group->getID(), 'users_id' => $post_only_id]);

        $allowed_form = $this->createAllowListForm(['group_ids' => [$member_group->getID()]], 'Allowed group');
        $denied_form = $this->createAllowListForm(['group_ids' => [$other_group->getID()]], 'Other group only');

        $this->login('post-only', 'postonly');
        $this->assertFormsVisibility([$allowed_form], [$denied_form]);
    }

    public function testFormAllowListParentGroup()
    {
        $post_only_id = getItemByTypeName(User::class, 'post-only', true);
        $entity_id = $this->getTestRootEntity(true);

        $parent_group = $this->createItem(Group::class, [
            'name' => 'Form parent group',
            'entities_id' => $entity_id,
            'is_recursive' => 1,
        ]);
        $child_group = $this->createItem(Group::class, [
            'name' => 'Form child group',
            'entities_id' => $entity_id,
            'is_recursive' => 1,
            'groups_id' => $parent_group->getID(),
        ]);
        $unrelated_group = $this->createItem(Group::class, ['name' => 'Form unrelated group', 'entities_id' => $entity_id]);
        // User is only a direct member of the child group
        $this->createItem(Group_User::class, ['groups_id' => $child_group->getID(), 'users_id' => $post_only_id]);

        $parent_form = $this->createAllowListForm(['group_ids' => [$parent_group->getID()]], 'Allowed via parent group');
        $child_form = $this->createAllowListForm(['group_ids' => [$child_group->getID()]], 'Allowed via child group');
        $denied_form = $this->createAllowListForm(['group_ids' => [$unrelated_group->getID()]], 'Unrelated group only');

        $this->login('post-only', 'postonly');
        $this->assertFormsVisibility([$parent_form, $child_form], [$denied_form]);
    }

    public function testFormAllowListSpecificProfile()
    {
        $post_only_id = getItemByTypeName(User::class, 'post-only', true);
        $user_profiles = array_column(
            getAllDataFromTable(Profile_User::getTable(), ['users_id' => $post_only_id]),
            'profiles_id'
        );
        $this->assertCount(1, $user_profiles);
        $active_profile_id = (int) reset($user_profiles);
        // Any profile other than the user's one
        $other_profile_id = $active_profile_id === 4 ? 1 : 4;

        $allowed_form = $this->createAllowListForm(['profile_ids' => [$active_profile_id]], 'Allowed profile');
        $denied_form = $this->createAllowListForm(['profile_ids' => [$other_profile_id]], 'Other profile only');

        $this->login('post-only', 'postonly');
        $this->assertFormsVisibility([$allowed_form], [$denied_form]);
    }

    public function testFormAllowListNoMatchingRule()
    {
        $post_only_id = getItemByTypeName(User::class, 'post-only', true);

        $empty_form = $this->createAllowListForm([], 'Empty allow list');
        $user_form = $this->createAllowListForm(['user_ids' => [$post_only_id]], 'Allowed user');

        $this->login('post-only', 'postonly');
        $this->assertFormsVisibility([$user_form], [$empty_form]);
    }

    /**
     * @return array<string, array{0: array<string, int>}>
     */
    public static function unpublishedFormStateProvider(): array
    {
        return [
            'draft'    => [['is_draft' => 1]],
            'deleted'  => [['is_deleted' => 1]],
            'inactive' => [['is_active' => 0]],
        ];
    }

    #[DataProvider('unpublishedFormStateProvider')]
    public function testUnpublishedFormsHiddenWithoutReadRight(array $state)
    {
        $everyone = ['user_ids' => ['all']];
        $published_form = $this->createAllowListForm($everyone, 'Published');
        $unpublished_form = $this->createAllowListForm($everyone, 'Unpublished', $state);

        // Even though everyone is allowed, regular users only see published, non-deleted, active forms
        $this->login('post-only', 'postonly');
        $this->assertFormsVisibility([$published_form], [$unpublished_form]);
    }

    #[DataProvider('unpublishedFormStateProvider')]
    public function testUnpublishedFormsVisibleWithReadRight(array $state)
    {
        $everyone = ['user_ids' => ['all']];
        $published_form = $this->createAllowListForm($everyone, 'Published');
        $unpublished_form = $this->createAllowListForm($everyone, 'Unpublished', $state);
        // Not allowed by any access control: only the READ right can grant visibility
        $no_access_form = $this->createAllowListForm([], 'No access control match', $state);

        // Default API user (super-admin) has the READ right on forms
        $this->login();
        $this->assertFormsVisibility([$published_form, $unpublished_form, $no_access_form], []);
    }

    public function testWriteWithMismatchedParentsReturnsNotFound()
    {
        $form_a = $this->createEveryoneForm();
        $form_b = $this->createEveryoneForm();
        $section_a = (int) array_key_first(getAllDataFromTable(Section::getTable(), ['forms_forms_id' => $form_a]));
        $section_b = (int) array_key_first(getAllDataFromTable(Section::getTable(), ['forms_forms_id' => $form_b]));
        $question_b = (int) array_key_first(getAllDataFromTable(Question::getTable(), ['forms_sections_id' => $section_b]));

        $this->login();

        // Section of form B addressed through form A
        $this->api->call(new Request('PATCH', "/Form/{$form_a}/Section/{$section_b}"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('DELETE', "/Form/{$form_a}/Section/{$section_b}"), function ($call) {
            $call->response->isNotFoundError();
        });
        // Question of section B addressed through section A
        $this->api->call(new Request('PATCH', "/Form/{$form_a}/Section/{$section_a}/Question/{$question_b}"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('DELETE', "/Form/{$form_a}/Section/{$section_a}/Question/{$question_b}"), function ($call) {
            $call->response->isNotFoundError();
        });

        // Targets were left untouched
        $this->assertEquals(1, countElementsInTable(Section::getTable(), ['id' => $section_b]));
        $this->assertEquals(1, countElementsInTable(Question::getTable(), ['id' => $question_b]));
    }

    public function testCRUDFormNoRights()
    {
        $super_admin_form_id = $this->createSuperAdminOnlyForm();
        $everyone_form_id = $this->createEveryoneForm();

        $this->login('post-only', 'postonly');

        $this->api->call(new Request('GET', '/Form'), function ($call) use ($everyone_form_id, $super_admin_form_id) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($everyone_form_id, $super_admin_form_id) {
                    $form_ids = array_column($content, 'id');
                    $this->assertContains($everyone_form_id, $form_ids);
                    $this->assertNotContains($super_admin_form_id, $form_ids);
                });
        });

        $this->api->call(new Request('GET', "/Form/{$super_admin_form_id}"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('GET', "/Form/{$everyone_form_id}"), function ($call) {
            $call->response->isOK();
        });

        // Cannot update or delete any form
        $this->api->call(new Request('PATCH', "/Form/{$super_admin_form_id}"), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('PATCH', "/Form/{$everyone_form_id}"), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('DELETE', "/Form/{$super_admin_form_id}"), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('DELETE', "/Form/{$everyone_form_id}"), function ($call) {
            $call->response->isAccessDenied();
        });

        // Cannot create new form
        $create_request = new Request('POST', '/Form');
        $create_request->setParameter('uuid', UuidV4::uuid4()->toString());
        $create_request->setParameter('name', 'Forbidden');
        $create_request->setParameter('is_active', 1);
        $create_request->setParameter('entities_id', $this->getTestRootEntity(true));
        $create_request->setParameter('render_layout', 'step_by_step');
        $create_request->setParameter('submit_button_visibility_strategy', 'always_visible');
        $create_request->setParameter('submit_button_conditions', '[]');
        $this->api->call($create_request, function ($call) {
            $call->response->isAccessDenied();
        });
    }

    public function testCRUDFormSection()
    {
        $everyone_form_id = $this->createEveryoneForm();
        $this->api->autoTestCRUD(
            endpoint: "/Form/{$everyone_form_id}/Section",
            create_params: ['name' => 'New section'],
            update_params: ['name' => 'Updated section name']
        );
    }

    public function testCRUDFormSectionNoRights()
    {
        $super_admin_form_id = $this->createSuperAdminOnlyForm();
        $everyone_form_id = $this->createEveryoneForm();

        $this->login('post-only', 'postonly');

        $this->api->call(new Request('GET', "/Form/{$super_admin_form_id}/Section"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('GET', "/Form/{$everyone_form_id}/Section"), function ($call) {
            $call->response->isOK();
        });

        $super_admin_form_section = array_column(getAllDataFromTable(Section::getTable(), ['forms_forms_id' => $super_admin_form_id]), 'id');
        $everyone_form_section = array_column(getAllDataFromTable(Section::getTable(), ['forms_forms_id' => $everyone_form_id]), 'id');
        $super_admin_form_section = reset($super_admin_form_section);
        $everyone_form_section = reset($everyone_form_section);

        // Cannot create, update or delete any section in any form
        $this->api->call(new Request('POST', "/Form/{$super_admin_form_id}/Section"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('POST', "/Form/{$everyone_form_id}/Section"), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('PATCH', "/Form/{$super_admin_form_id}/Section/{$super_admin_form_section}"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('PATCH', "/Form/{$everyone_form_id}/Section/{$everyone_form_section}"), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('DELETE', "/Form/{$super_admin_form_id}/Section/{$super_admin_form_section}"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('DELETE', "/Form/{$everyone_form_id}/Section/{$everyone_form_section}"), function ($call) {
            $call->response->isAccessDenied();
        });
    }

    public function testCRUDFormQuestion()
    {
        $everyone_form_id = $this->createEveryoneForm();
        $everyone_form_section = array_column(getAllDataFromTable(Section::getTable(), ['forms_forms_id' => $everyone_form_id]), 'id');
        $everyone_form_section = reset($everyone_form_section);

        $this->api->autoTestCRUD(
            endpoint: "/Form/{$everyone_form_id}/Section/{$everyone_form_section}/Question",
            create_params: [
                'name' => 'New question',
                'type' => QuestionTypeShortText::class,
                'visibility_strategy' => 'always_visible',
                'visibility_conditions' => '[]',
                'validation_strategy' => 'no_validation',
                'validation_conditions' => '[]',
            ],
            update_params: ['name' => 'Updated question name']
        );
    }

    public function testCRUDFormQuestionNoRights()
    {
        $super_admin_form_id = $this->createSuperAdminOnlyForm();
        $everyone_form_id = $this->createEveryoneForm();

        $super_admin_form_section = array_column(getAllDataFromTable(Section::getTable(), ['forms_forms_id' => $super_admin_form_id]), 'id');
        $everyone_form_section = array_column(getAllDataFromTable(Section::getTable(), ['forms_forms_id' => $everyone_form_id]), 'id');
        $super_admin_form_section = reset($super_admin_form_section);
        $everyone_form_section = reset($everyone_form_section);

        $this->login('post-only', 'postonly');

        $this->api->call(new Request('GET', "/Form/{$super_admin_form_id}/Section/{$super_admin_form_section}/Question"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('GET', "/Form/{$everyone_form_id}/Section/{$everyone_form_section}/Question"), function ($call) {
            $call->response->isOK();
        });

        $super_admin_form_question = array_column(getAllDataFromTable(Question::getTable(), ['forms_sections_id' => $super_admin_form_section]), 'id');
        $everyone_form_question = array_column(getAllDataFromTable(Question::getTable(), ['forms_sections_id' => $everyone_form_section]), 'id');
        $super_admin_form_question = reset($super_admin_form_question);
        $everyone_form_question = reset($everyone_form_question);

        // Cannot create, update or delete any question in any form
        $this->api->call(new Request('POST', "/Form/{$super_admin_form_id}/Section/{$super_admin_form_section}/Question"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('POST', "/Form/{$everyone_form_id}/Section/{$everyone_form_section}/Question"), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('PATCH', "/Form/{$super_admin_form_id}/Section/{$super_admin_form_section}/Question/{$super_admin_form_question}"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('PATCH', "/Form/{$everyone_form_id}/Section/{$everyone_form_section}/Question/{$everyone_form_question}"), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('DELETE', "/Form/{$super_admin_form_id}/Section/{$super_admin_form_section}/Question/{$super_admin_form_question}"), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('DELETE', "/Form/{$everyone_form_id}/Section/{$everyone_form_section}/Question/{$everyone_form_question}"), function ($call) {
            $call->response->isAccessDenied();
        });
    }

    public function testGraphQL()
    {
        $graphql = <<<GRAPHQL
            query {
                Form {
                    id name form_description illustration is_recursive is_active is_deleted is_pinned is_draft
				    category { id name }
				    entity { id name }
				    sections { id name questions { id name type } }
                }
            }
GRAPHQL;
        $request = new Request('POST', '/graphql', [], $graphql);
        $everyone_form_id = $this->createEveryoneForm();
        $super_admin_form_id = $this->createSuperAdminOnlyForm();

        $this->login();
        $this->api->call($request, function ($call) use ($everyone_form_id, $super_admin_form_id) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($everyone_form_id, $super_admin_form_id) {
                    $this->assertArrayHasKey('data', $content);
                    $this->assertArrayHasKey('Form', $content['data']);

                    $forms_ids = array_column($content['data']['Form'], 'id');
                    $this->assertContains($everyone_form_id, $forms_ids);
                    $this->assertContains($super_admin_form_id, $forms_ids);

                    // Ensure each form has at least one section and each section has at least one question to identify join issues
                    foreach ($content['data']['Form'] as $form) {
                        $this->assertNotEmpty($form['sections']);
                        foreach ($form['sections'] as $section) {
                            $this->assertNotEmpty($section['questions']);
                        }
                    }
                });
        });
    }

    public function testGraphQLNoRight()
    {
        $graphql = <<<GRAPHQL
            query {
                Form {
                    id name form_description illustration is_recursive is_active is_deleted is_pinned is_draft
				    category { id name }
				    entity { id name }
				    sections { id name questions { id name type } }
                }
            }
GRAPHQL;
        $request = new Request('POST', '/graphql', [], $graphql);
        $everyone_form_id = $this->createEveryoneForm();
        $super_admin_form_id = $this->createSuperAdminOnlyForm();

        $this->login('post-only', 'postonly');
        $this->api->call($request, function ($call) use ($everyone_form_id, $super_admin_form_id) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($everyone_form_id, $super_admin_form_id) {
                    $this->assertArrayHasKey('data', $content);
                    $this->assertArrayHasKey('Form', $content['data']);

                    $this->assertContains($everyone_form_id, array_column($content['data']['Form'], 'id'));
                    $this->assertNotContains($super_admin_form_id, array_column($content['data']['Form'], 'id'));

                    // Ensure each form has at least one section and each section has at least one question to identify join issues
                    foreach ($content['data']['Form'] as $form) {
                        $this->assertNotEmpty($form['sections']);
                        foreach ($form['sections'] as $section) {
                            $this->assertNotEmpty($section['questions']);
                        }
                    }
                });
        });
    }

    public function testGraphQLFormById()
    {
        $form_id = $this->createEveryoneForm();
        $other_form_id = $this->createEveryoneForm();
        $super_admin_form_id = $this->createSuperAdminOnlyForm();

        $query = static fn(string $args) => new Request('POST', '/graphql', [], "query { Form({$args}) { id } }");
        $get_ids = function (Request $request) {
            $ids = null;
            $this->api->call($request, function ($call) use (&$ids) {
                $call->response->isOK()->jsonContent(function ($content) use (&$ids) {
                    $this->assertArrayNotHasKey('errors', $content);
                    $ids = array_column($content['data']['Form'], 'id');
                });
            });
            return $ids;
        };

        $this->login();
        $this->assertSame([$form_id], $get_ids($query("id: {$form_id}")));
        $this->assertSame([$other_form_id], $get_ids($query("id: {$other_form_id}")));
        // id and filter are ANDed
        $this->assertSame([], $get_ids($query("id: {$form_id}, filter: \"id=={$other_form_id}\"")));

        // Readability is still enforced when asking for a specific ID
        $this->login('post-only', 'postonly');
        $this->assertSame([$form_id], $get_ids($query("id: {$form_id}")));
        $this->assertSame([], $get_ids($query("id: {$super_admin_form_id}")));
    }

    public function testGraphQLFormVisibility()
    {
        $this->login();

        $builder = new FormBuilder();
        $builder->addQuestion('Question 1', QuestionTypeShortText::class);
        $builder->addQuestion('Question 2', QuestionTypeShortText::class);
        $builder->setQuestionVisibility('Question 2', VisibilityStrategy::VISIBLE_IF, [
            [
                'logic_operator' => LogicOperator::AND,
                'item_name'      => 'Question 1',
                'item_type'      => Type::QUESTION,
                'value_operator' => ValueOperator::EQUALS,
                'value'          => 'show',
            ],
        ]);
        $form = $this->createForm($builder);
        $question_1 = $this->getQuestionId($form, 'Question 1');
        $question_2 = $this->getQuestionId($form, 'Question 2');

        foreach (['show' => true, 'hide' => false] as $answer => $expected) {
            $graphql = <<<GRAPHQL
                query {
                    Form(id: {$form->getID()}) {
                        visibility(answers: [{id: {$question_1}, value: "{$answer}"}]) {
                            form_visibility
                            questions_visibility { id is_visible }
                        }
                    }
                }
GRAPHQL;
            $this->api->call(new Request('POST', '/graphql', [], $graphql), function ($call) use ($question_1, $question_2, $expected) {
                $call->response
                    ->isOK()
                    ->jsonContent(function ($content) use ($question_1, $question_2, $expected) {
                        $this->assertArrayNotHasKey('errors', $content, json_encode($content['errors'] ?? []));
                        $visibility = $content['data']['Form'][0]['visibility'];
                        $this->assertTrue($visibility['form_visibility']);
                        $questions = array_column($visibility['questions_visibility'], 'is_visible', 'id');
                        $this->assertTrue($questions[$question_1]);
                        $this->assertSame($expected, $questions[$question_2]);
                    });
            });
        }
    }

    public function testGraphQLFormVisibilityWithStructuredAnswers()
    {
        $this->login();

        $category = $this->createItem(ITILCategory::class, [
            'name'        => 'Visibility category',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $category_value = ['itemtype' => ITILCategory::class, 'items_id' => $category->getID()];

        $builder = new FormBuilder();
        $builder->addQuestion(
            'Category',
            QuestionTypeItemDropdown::class,
            extra_data: json_encode(new QuestionTypeItemDropdownExtraDataConfig(ITILCategory::class))
        );
        $builder->addQuestion('Text', QuestionTypeShortText::class);
        $builder->addQuestion('Shown for category', QuestionTypeShortText::class);
        $builder->addQuestion('Shown for text', QuestionTypeShortText::class);
        $builder->setQuestionVisibility('Shown for category', VisibilityStrategy::VISIBLE_IF, [
            [
                'logic_operator' => LogicOperator::AND,
                'item_name'      => 'Category',
                'item_type'      => Type::QUESTION,
                'value_operator' => ValueOperator::EQUALS,
                'value'          => $category_value,
            ],
        ]);
        // A text answer which looks like JSON must not be decoded
        $builder->setQuestionVisibility('Shown for text', VisibilityStrategy::VISIBLE_IF, [
            [
                'logic_operator' => LogicOperator::AND,
                'item_name'      => 'Text',
                'item_type'      => Type::QUESTION,
                'value_operator' => ValueOperator::CONTAINS,
                // Not valid JSON, so the condition value itself is kept as a string
                'value'          => '[1',
            ],
        ]);
        $form = $this->createForm($builder);

        // addslashes() to embed the value in a GraphQL string literal
        $category_answer = addslashes(json_encode($category_value));
        $graphql = <<<GRAPHQL
            query {
                Form(id: {$form->getID()}) {
                    visibility(answers: [
                        {id: {$this->getQuestionId($form, 'Category')}, value: "{$category_answer}"},
                        {id: {$this->getQuestionId($form, 'Text')}, value: "[1]"}
                    ]) {
                        questions_visibility { id is_visible }
                    }
                }
            }
GRAPHQL;
        $this->api->call(new Request('POST', '/graphql', [], $graphql), function ($call) use ($form) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($form) {
                    $this->assertArrayNotHasKey('errors', $content, json_encode($content['errors'] ?? []));
                    $questions = array_column($content['data']['Form'][0]['visibility']['questions_visibility'], 'is_visible', 'id');
                    $this->assertTrue($questions[$this->getQuestionId($form, 'Shown for category')]);
                    $this->assertTrue($questions[$this->getQuestionId($form, 'Shown for text')]);
                });
        });
    }

    public function testFormVisibility()
    {
        $this->login();

        $builder = new FormBuilder();
        $builder->addQuestion('Question 1', QuestionTypeShortText::class, 'show');
        $builder->addQuestion('Question 2', QuestionTypeShortText::class);
        $builder->setQuestionVisibility('Question 2', VisibilityStrategy::VISIBLE_IF, [
            [
                'logic_operator' => LogicOperator::AND,
                'item_name'      => 'Question 1',
                'item_type'      => Type::QUESTION,
                'value_operator' => ValueOperator::EQUALS,
                'value'          => 'show',
            ],
        ]);
        $form = $this->createForm($builder);
        $question_1 = $this->getQuestionId($form, 'Question 1');
        $question_2 = $this->getQuestionId($form, 'Question 2');

        $assert_visible = function (array $body, bool $expected) use ($form, $question_2) {
            $request = new Request('POST', "/Form/{$form->getID()}/Visibility", ['Content-Type' => 'application/json'], json_encode((object) $body));
            $this->api->call($request, function ($call) use ($question_2, $expected) {
                $call->response
                    ->isOK()
                    ->jsonContent(function ($content) use ($question_2, $expected) {
                        $this->assertTrue($content['form_visibility']);
                        $questions = array_column($content['questions_visibility'], 'is_visible', 'id');
                        $this->assertSame($expected, $questions[$question_2]);
                    });
            });
        };

        // The initial state is based on the default values
        $assert_visible([], true);
        $assert_visible(['answers' => [['id' => $question_1, 'value' => 'hide']]], false);
        $assert_visible(['answers' => [['id' => $question_1, 'value' => 'show']]], true);

        $request = new Request('POST', "/Form/{$form->getID()}/Visibility", ['Content-Type' => 'application/json'], json_encode(['answers' => 'show']));
        $this->api->call($request, function ($call) {
            $call->response->status(fn($status) => $this->assertSame(400, $status));
        });
    }

    public function testFormVisibilityNoRight()
    {
        $form_id = $this->createSuperAdminOnlyForm();

        $this->login('post-only', 'postonly');
        $this->api->call(new Request('POST', "/Form/{$form_id}/Visibility"), function ($call) {
            $call->response->isNotFoundError();
        });
    }

    public function testSubmitFormAnswers()
    {
        $this->login();

        $builder = new FormBuilder();
        $builder->addQuestion('Name', QuestionTypeShortText::class, is_mandatory: true);
        $form = $this->createForm($builder);
        $question_id = $this->getQuestionId($form, 'Name');

        $request = fn(array $answers) => new Request('POST', "/Form/{$form->getID()}/Answers", ['Content-Type' => 'application/json'], json_encode(['answers' => $answers]));

        // Mandatory question is not answered
        $this->api->call($request([]), function ($call) {
            $call->response->status(fn($status) => $this->assertSame(400, $status));
        });
        // Unknown question
        $this->api->call($request([['id' => $question_id, 'value' => 'Test'], ['id' => 999999, 'value' => 'Test']]), function ($call) {
            $call->response->status(fn($status) => $this->assertSame(400, $status));
        });
        $this->assertSame(0, countElementsInTable(AnswersSet::getTable(), ['forms_forms_id' => $form->getID()]));

        $this->api->call($request([['id' => $question_id, 'value' => 'Test']]), function ($call) use ($form) {
            $call->response->status(fn($status) => $this->assertSame(201, $status));
            $call->response->jsonContent(function ($content) use ($form) {
                $answers_set = new AnswersSet();
                $this->assertTrue($answers_set->getFromDB($content['id']));
                $this->assertSame($form->getID(), $answers_set->fields['forms_forms_id']);
                $this->assertContains(Ticket::class, array_column($content['created_items'], 'itemtype'));
            });
        });
    }

    public function testSubmitFormAnswersNoRight()
    {
        $form_id = $this->createSuperAdminOnlyForm();

        $this->login('post-only', 'postonly');
        $request = new Request('POST', "/Form/{$form_id}/Answers", ['Content-Type' => 'application/json'], json_encode(['answers' => []]));
        $this->api->call($request, function ($call) {
            $call->response->isAccessDenied();
        });
    }

    public function testNoDirectGraphQLQueryOnChildSchemas()
    {
        $child_schemas = ['FormSection', 'FormQuestion', 'FormAccessControl'];
        $this->login();
        foreach ($child_schemas as $child) {
            $graphql = "query { $child { id } }";
            $request = new Request('POST', '/graphql', [], $graphql);
            $this->api->call($request, function ($call) use ($child) {
                $call->response
                    ->isOK()
                    ->jsonContent(function ($content) use ($child) {
                        $this->assertArrayHasKey('errors', $content);
                        $this->assertStringContainsString("Cannot query field \"$child\" on type \"Query\"", $content['errors'][0]['message']);
                    });
            });
        }
    }
}
