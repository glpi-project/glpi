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

namespace tests\units\Glpi\Controller\Form;

use Entity;
use Glpi\Controller\Form\QuestionActorsDropdownController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Form\Dropdown\FormActorsDropdown;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use Group;
use PHPUnit\Framework\Attributes\DataProvider;
use Session;
use Supplier;
use Symfony\Component\HttpFoundation\Request;
use User;

final class QuestionActorsDropdownControllerTest extends DbTestCase
{
    use FormTesterTrait;

    public static function fetchValuesProvider(): iterable
    {
        $default_dataset = [
            // Default users: _test_user, glpi, normal, post-only, tech, Smith John
            'users' => [],
            // Default groups: _test_group_1, _test_group_2
            'groups' => [],
            // Default suppliers: _suplier01_name, _suplier02_name
            'suppliers' => [],
        ];

        yield 'No parameters' => [
            'dataset' => $default_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [User::class, Group::class, Supplier::class],
            ]),
            'expected' => [
                "_test_user",
                "glpi",
                "normal",
                "post-only",
                "tech",
                "Smith John",
                "_test_group_1",
                "_test_group_2",
                "_suplier01_name",
                "_suplier02_name",
            ],
        ];
        yield 'With "Smith" filter' => [
            'dataset' => $default_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [User::class, Group::class, Supplier::class],
                'searchText' => 'Smith',
            ]),
            'expected' => [
                "Smith John",
            ],
        ];
        yield 'With "1" filter' => [
            'dataset' => $default_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [User::class, Group::class, Supplier::class],
                'searchText' => '1',
            ]),
            'expected' => [
                "Smith John", // Login is jsmith123
                "_test_group_1",
                "_suplier01_name",
            ],
        ];
        yield 'Only users' => [
            'dataset' => $default_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [User::class],
            ]),
            'expected' => [
                "_test_user",
                "glpi",
                "normal",
                "post-only",
                "tech",
                "Smith John",
            ],
        ];
        yield 'Only groups' => [
            'dataset' => $default_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [Group::class],
            ]),
            'expected' => [
                "_test_group_1",
                "_test_group_2",
            ],
        ];
        yield 'Only suppliers' => [
            'dataset' => $default_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [Supplier::class],
            ]),
            'expected' => [
                "_suplier01_name",
                "_suplier02_name",
            ],
        ];
        yield 'User + Groups' => [
            'dataset' => $default_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [User::class, Group::class],
            ]),
            'expected' => [
                "_test_user",
                "glpi",
                "normal",
                "post-only",
                "tech",
                "Smith John",
                "_test_group_1",
                "_test_group_2",
            ],
        ];
        yield 'User + Supplier' => [
            'dataset' => $default_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [User::class, Supplier::class],
            ]),
            'expected' => [
                "_test_user",
                "glpi",
                "normal",
                "post-only",
                "tech",
                "Smith John",
                "_suplier01_name",
                "_suplier02_name",
            ],
        ];
        yield 'Groups + Supplier' => [
            'dataset' => $default_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [Group::class, Supplier::class],
            ]),
            'expected' => [
                "_test_group_1",
                "_test_group_2",
                "_suplier01_name",
                "_suplier02_name",
            ],
        ];

        // Create a lot of items to make sure we can trigger pagination
        $big_dataset = $default_dataset;
        for ($i = 0; $i < 10; $i++) {
            $big_dataset['users'][]     = ['name' => "User $i - test pagination"];
            $big_dataset['groups'][]    = ['name' => "Group $i - test pagination"];
            $big_dataset['suppliers'][] = ['name' => "Supplier $i - test pagination"];
        }

        yield 'Page 1' => [
            'dataset' => $big_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [User::class, Group::class, Supplier::class],
                'page' => 1,
                'page_limit' => 2,
                'searchText' => 'test pagination',
            ]),
            'expected' => [
                "User 0 - test pagination",
                "User 1 - test pagination",
                "Group 0 - test pagination",
                "Group 1 - test pagination",
                "Supplier 0 - test pagination",
                "Supplier 1 - test pagination",
            ],
        ];
        yield 'Page 2' => [
            'dataset' => $big_dataset,
            'request' => Request::create('', 'POST', [
                'allowed_types' => [User::class, Group::class, Supplier::class],
                'page' => 2,
                'page_limit' => 2,
                'searchText' => 'test pagination',
            ]),
            'expected' => [
                "User 2 - test pagination",
                "User 3 - test pagination",
                "Group 2 - test pagination",
                "Group 3 - test pagination",
                "Supplier 2 - test pagination",
                "Supplier 3 - test pagination",
            ],
        ];
    }

    #[DataProvider('fetchValuesProvider')]
    public function testFetchValuesWithDefaultDataset(
        array $dataset,
        Request $request,
        array $expected,
    ): void {
        // Arrange: create a set of users
        $this->login();
        $entities_id = $this->getTestRootEntity(only_id: true);
        foreach ($dataset['users'] as $user) {
            $user['_entities_id'] = $entities_id;
            $this->createItem(User::class, $user);
        }
        foreach ($dataset['groups'] as $group) {
            $group['entities_id'] = $entities_id;
            $this->createItem(Group::class, $group);
        }
        foreach ($dataset['suppliers'] as $supplier) {
            $supplier['entities_id'] = $entities_id;
            $this->createItem(Supplier::class, $supplier);
        }

        // Act: fetch dropdown values
        $this->login();

        // Request must contain a valid IDOR token for the current session
        $token = Session::getNewIDORToken(
            FormActorsDropdown::class,
            [
                'allowed_types'    => $request->get('allowed_types', []),
                'right_for_users'  => $request->get('right_for_users', 'all'),
                'group_conditions' => $request->get('group_conditions', []),
            ],
        );
        $request->request->set('_idor_token', $token);

        $controller = new QuestionActorsDropdownController();
        $response = $controller->__invoke($request);
        $values = json_decode($response->getContent(), associative: true);
        $text_values = $this->extractTextFromOutput($values);

        // Assert: compare the values with the expectations
        $this->assertEquals($expected, $text_values);
        $this->assertEquals(count($expected), $values['count']);
    }

    public function testFetchValuesWithMissingIdorToken(): void
    {
        // Arrange: create request
        $this->login();

        $request = Request::create('', 'POST', [
            'allowed_types' => [User::class, Group::class, Supplier::class],
            'page' => 1,
            'page_limit' => 2,
            'searchText' => 'test pagination',
        ]);

        // Act: fetch dropdown values
        $controller = new QuestionActorsDropdownController();
        $this->expectException(AccessDeniedHttpException::class);
        $controller->__invoke($request);
    }

    public function testFetchValuesWithInvalidIdorToken(): void
    {
        // Arrange: create request
        $this->login();

        $request = Request::create('', 'POST', [
            '_idor_token'   => Session::getNewIDORToken(
                FormActorsDropdown::class,
                [
                    'group_conditions' => ['is_watcher' => 1],
                ],
            ),
            'allowed_types'    => [User::class, Group::class],
            'group_conditions' => [], // differs from token
            'page' => 1,
            'page_limit' => 2,
            'searchText' => 'test pagination',
        ]);

        // Act: fetch dropdown values
        // Assert: an access denied exception is thrown
        $controller = new QuestionActorsDropdownController();
        $this->expectException(AccessDeniedHttpException::class);
        $controller->__invoke($request);
    }

    public function testFetchValuesIgnoresUnexpectedGroupConditions(): void
    {
        // Arrange: create a group that is both a requester and a task group
        $this->login();
        $this->createItem(Group::class, [
            'name'         => 'Group with whitelisted conditions',
            'entities_id'  => $this->getTestRootEntity(only_id: true),
            'is_requester' => 1,
            'is_task'      => 1,
        ]);

        // The token only covers `is_requester`, `is_task` is added to the posted conditions
        $request = Request::create('', 'POST', [
            '_idor_token'      => Session::getNewIDORToken(
                FormActorsDropdown::class,
                [
                    'allowed_types'    => [Group::class],
                    'right_for_users'  => 'all',
                    'group_conditions' => ['is_requester' => 1],
                ],
            ),
            'allowed_types'    => [Group::class],
            'right_for_users'  => 'all',
            'group_conditions' => ['is_requester' => 1, 'is_task' => 0],
            'page'             => 1,
            'page_limit'       => 10,
            'searchText'       => 'Group with whitelisted conditions',
        ]);

        // Act: fetch dropdown values
        // Assert: an access denied exception is thrown
        $controller = new QuestionActorsDropdownController();
        $this->expectException(AccessDeniedHttpException::class);
        $controller->__invoke($request);
    }

    public static function formAdministratorEntityProvider(): iterable
    {
        yield 'Form in the active entity' => [
            'form_entity' => '_test_child_1',
            'is_allowed'  => true,
        ];
        yield 'Form in another entity' => [
            'form_entity' => '_test_child_2',
            'is_allowed'  => false,
        ];
    }

    #[DataProvider('formAdministratorEntityProvider')]
    public function testFormAdministratorAccessDependsOnFormEntity(
        string $form_entity,
        bool $is_allowed,
    ): void {
        $builder = new FormBuilder();
        $builder->setEntitiesId(getItemByTypeName(Entity::class, $form_entity, true));
        $builder->setUseDefaultAccessPolicies(false);
        $form = $this->createForm($builder);

        $this->login();
        $this->setEntity('_test_child_1', false);

        $token_parameters = [
            'allowed_types'    => [User::class],
            'right_for_users'  => 'all',
            'group_conditions' => [],
        ];
        $request = Request::create('', 'POST', $token_parameters + [
            '_idor_token' => Session::getNewIDORToken(FormActorsDropdown::class, $token_parameters),
            'form_id'     => $form->getID(),
        ]);

        if (!$is_allowed) {
            $this->expectException(AccessDeniedHttpException::class);
        }
        $response = (new QuestionActorsDropdownController())->__invoke($request);
        $this->assertSame(200, $response->getStatusCode());
    }

    private function extractTextFromOutput(array $dropdown_output): array
    {
        // Helper method to compare expected results more easily
        $text_values = [];
        foreach ($dropdown_output['results'] as $results) {
            foreach ($results['children'] as $item) {
                $text_values[] = $item['text'];
            }
        }
        return $text_values;
    }
}
