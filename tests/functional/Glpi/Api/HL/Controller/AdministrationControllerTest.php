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

use CommonITILObject;
use Glpi\Api\HL\Middleware\InternalAuthMiddleware;
use Glpi\Event;
use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AdministrationControllerTest extends HLAPITestCase
{
    public function testSearchUsers()
    {
        $this->api->call(new Request('GET', '/Administration/User'), function ($call) {
            $call->response
                ->isUnauthorizedError();
        });

        $this->login();
        $this->api->call(new Request('GET', '/Administration/User'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertNotEmpty($content);
                    foreach ($content as $v) {
                        $this->assertTrue(is_array($v));
                        $this->assertCount(4, array_intersect(array_keys($v), ['id', 'username', 'realname', 'firstname']));
                        // Should never have "name" field as it should be mapped to "username"
                        // Should never pass the password fields to the client
                        $this->assertCount(0, array_intersect(array_keys($v), ['name', 'password', 'password2']));
                    }
                });
        });

        // Test a basic RSQL filter
        $request = new Request('GET', '/Administration/User');
        $request->setParameter('filter', 'username==' . TU_USER);
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $user = $content[0];
                    $this->assertGreaterThan(0, $user['id']);
                    $this->assertEquals(TU_USER, $user['username']);
                    $this->assertGreaterThanOrEqual(1, $user['emails']);
                });
        });

        $request = new Request('GET', '/Administration/User');
        $request->setParameter('filter', 'emails.email=like=*glpi.com');
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $user = $content[0];
                    $this->assertGreaterThan(0, $user['id']);
                    $this->assertEquals(TU_USER, $user['username']);
                    $this->assertGreaterThanOrEqual(1, $user['emails']);
                });
        });
    }

    public function testSearchUserPagination()
    {
        $this->api->autoTestSearch('/Administration/User', [
            [
                'firstname' => 'Test',
                'realname'  => 'User',
            ],
            [
                'firstname' => 'Test2',
                'realname'  => 'User2',
            ],
            [
                'firstname' => 'Test3',
                'realname'  => 'User3',
            ],
        ], 'username');
    }

    public function testUserSearchByEmail()
    {
        $this->login();
        $request = new Request('GET', '/Administration/User');
        $request->setParameter('filter', 'emails.email==' . TU_USER . '@glpi.com');
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $user = $content[0];
                    $this->assertEquals(TU_USER, $user['username']);
                });
        });
    }

    public function testSearchGroups()
    {
        $this->api->autoTestSearch('/Administration/Group', [
            ['name' => __FUNCTION__ . '_1'],
            ['name' => __FUNCTION__ . '_2'],
            ['name' => __FUNCTION__ . '_3'],
        ]);
    }

    public function testSearchEntities()
    {
        $this->login();
        $this->api->autoTestSearch('/Administration/Entity', [
            [
                'name' => __FUNCTION__ . '_1',
                'parent' => getItemByTypeName('Entity', '_test_root_entity', true),
            ],
            [
                'name' => __FUNCTION__ . '_2',
                'parent' => getItemByTypeName('Entity', '_test_root_entity', true),
            ],
            [
                'name' => __FUNCTION__ . '_3',
                'parent' => getItemByTypeName('Entity', '_test_root_entity', true),
            ],
        ]);
    }

    public function testSearchProfiles()
    {
        $this->api->autoTestSearch('/Administration/Profile', [
            ['name' => __FUNCTION__ . '_1'],
            ['name' => __FUNCTION__ . '_2'],
            ['name' => __FUNCTION__ . '_3'],
        ]);
    }

    public static function getItemProvider()
    {
        return [
            ['User', getItemByTypeName('User', TU_USER, true)],
            ['Group', getItemByTypeName('Group', '_test_group_1', true)],
            ['Entity', getItemByTypeName('Entity', '_test_root_entity', true)],
            ['Profile', getItemByTypeName('Profile', 'Super-Admin', true)],
        ];
    }

    #[DataProvider('getItemProvider')]
    public function testGetItem(string $type, int $id)
    {
        $this->login('glpi', 'glpi');
        $this->api->call(new Request('GET', "/Administration/$type/$id"), function ($call) use ($id) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($id) {
                    $this->assertIsArray($content);
                    $this->assertEquals($id, $content['id']);
                });
        });
    }

    public function testGetUserByUsername()
    {
        $this->login();
        $this->api->call(new Request('GET', '/Administration/User/username/' . TU_USER), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertEquals(TU_USER, $content['username']);
                });
        });
    }

    public function testGetMe()
    {
        $this->login();
        $this->api->call(new Request('GET', '/Administration/User/me'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertEquals(TU_USER, $content['username']);
                });
        });

        // filters shouldn't affect /me
        $request = new Request('GET', '/Administration/User/me');
        $request->setParameter('filter', 'username==' . TU_USER . '_other');
        $this->api->call($request, function ($call) {
            $call->response->isNotFoundError();
        });
    }

    public function testGetMyEmails()
    {
        $this->login();
        $this->api->call(new Request('GET', '/Administration/User/me/email'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertNotEmpty($content);
                    $has_expected_email = false;
                    foreach ($content as $v) {
                        $this->assertIsArray($v);
                        $this->assertCount(3, array_intersect(array_keys($v), ['id', 'email', 'is_default']));
                        if ($v['email'] === TU_USER . '@glpi.com') {
                            $has_expected_email = true;
                        }
                    }
                    $this->assertTrue($has_expected_email);
                });
        });
    }

    public function testGetMySpecificEmail()
    {
        global $DB;

        $this->login();
        // Get ID of TU_USER email with email = TU_USER . '@glpi.com'
        $email_id = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_useremails',
            'WHERE'  => [
                'users_id' => getItemByTypeName('User', TU_USER, true),
                'email'    => TU_USER . '@glpi.com',
            ],
        ])->current()['id'];

        $this->api->call(new Request('GET', "/Administration/User/me/email/$email_id"), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(3, array_intersect(array_keys($content), ['id', 'email', 'is_default']));
                    $this->assertEquals(TU_USER . '@glpi.com', $content['email']);
                });
        });

        // Try getting an email that doesn't exist
        $this->api->call(new Request('GET', "/Administration/User/me/email/999999999"), function ($call) {
            $call->response->isNotFoundError();
        });

        // Log in as another user and try to get the email of the first user (should fail)
        $this->login('tech', 'tech');
        $this->api->call(new Request('GET', "/Administration/User/me/email/$email_id"), function ($call) {
            $call->response->isNotFoundError();
        });
    }

    private function addCustomUserPicture(int $user_id, string $picture_path)
    {
        global $DB;
        $picture_path = \Toolbox::savePicture($picture_path, '', true);
        $this->assertIsString($picture_path);
        $DB->update('glpi_users', [
            'id' => $user_id,
            'picture' => $picture_path,
        ], [
            'id' => $user_id,
        ]);
    }

    public function testGetMyPicture()
    {
        $this->login();
        $this->api->call(new Request('GET', '/Administration/User/me/picture'), function ($call) {
            $call->response
                ->isOK()
                ->content(function ($content) {
                    $this->assertEquals(file_get_contents(GLPI_ROOT . '/public/pics/picture.png'), $content);
                });
        });
        $this->addCustomUserPicture($_SESSION['glpiID'], GLPI_ROOT . '/tests/fixtures/uploads/foo.png');

        $this->api->call(new Request('GET', '/Administration/User/me'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertStringContainsString('/front/document.send.php', $content['picture']);
                });
        });

        $this->api->call(new Request('GET', '/Administration/User/me/picture'), function ($call) {
            $call->response
                ->isOK()
                ->content(function ($content) {
                    $this->assertEquals(file_get_contents(GLPI_ROOT . '/tests/fixtures/uploads/foo.png'), $content);
                });
        });
    }

    public function testGetUserPictureByID()
    {
        $this->login();

        $tu_id = getItemByTypeName('User', TU_USER, true);
        $this->api->call(new Request('GET', '/Administration/User/' . $tu_id . '/Picture'), function ($call) {
            $call->response
                ->isOK()
                ->content(function ($content) {
                    $this->assertEquals(file_get_contents(GLPI_ROOT . '/public/pics/picture.png'), $content);
                });
        });
        $this->addCustomUserPicture($_SESSION['glpiID'], GLPI_ROOT . '/tests/fixtures/uploads/foo.png');

        $this->api->call(new Request('GET', '/Administration/User/' . $tu_id . '/Picture'), function ($call) {
            $call->response
                ->isOK()
                ->content(function ($content) {
                    $this->assertEquals(file_get_contents(GLPI_ROOT . '/tests/fixtures/uploads/foo.png'), $content);
                });
        });
    }

    public function testGetUserPictureByUsername()
    {
        $this->login();

        $this->api->call(new Request('GET', '/Administration/User/username/' . TU_USER . '/Picture'), function ($call) {
            $call->response
                ->isOK()
                ->content(function ($content) {
                    $this->assertEquals(file_get_contents(GLPI_ROOT . '/public/pics/picture.png'), $content);
                });
        });
        $this->addCustomUserPicture($_SESSION['glpiID'], GLPI_ROOT . '/tests/fixtures/uploads/foo.png');

        $this->api->call(new Request('GET', '/Administration/User/username/' . TU_USER . '/Picture'), function ($call) {
            $call->response
                ->isOK()
                ->content(function ($content) {
                    $this->assertEquals(file_get_contents(GLPI_ROOT . '/tests/fixtures/uploads/foo.png'), $content);
                });
        });
    }

    public function testGetUserPictureOfUnknownUser(): void
    {
        $this->login();

        $this->api->call(new Request('GET', '/Administration/User/999999999/Picture'), function ($call) {
            $call->response->isNotFoundError();
        });
        $this->api->call(new Request('GET', '/Administration/User/username/unknownuser999/Picture'), function ($call) {
            $call->response->isNotFoundError();
        });
    }

    public function testGetUserPictureWithoutUserReadRight(): void
    {
        // Self-Service profile cannot read users
        $this->login('post-only', 'postonly');

        $glpi_id = getItemByTypeName('User', 'glpi', true);
        $this->api->call(new Request('GET', '/Administration/User/' . $glpi_id . '/Picture'), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('GET', '/Administration/User/username/glpi/Picture'), function ($call) {
            $call->response->isAccessDenied();
        });

        // Unknown users get the same answer, so that the existence of an account is not disclosed
        $this->api->call(new Request('GET', '/Administration/User/999999999/Picture'), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('GET', '/Administration/User/username/unknownuser999/Picture'), function ($call) {
            $call->response->isAccessDenied();
        });

        // But can still get its own picture
        $own_id = getItemByTypeName('User', 'post-only', true);
        $this->api->call(new Request('GET', '/Administration/User/' . $own_id . '/Picture'), function ($call) {
            $call->response->isOK();
        });
    }

    public function testUpdateAndDeleteUserWithoutReadRightDoNotDiscloseExistence(): void
    {
        $this->login('post-only', 'postonly');
        $glpi_id = getItemByTypeName('User', 'glpi', true);

        foreach (['PATCH', 'DELETE'] as $method) {
            foreach ([$glpi_id, 999999999, 'username/glpi', 'username/unknownuser999'] as $user_path) {
                $this->api->call(new Request($method, "/Administration/User/{$user_path}"), function ($call) {
                    $call->response->isAccessDenied();
                });
            }
        }
    }

    public function testGetUserPictureOfUserFromNonVisibleEntity(): void
    {
        $this->loginWeb();
        $create_user = fn(string $name, string $entity) => $this->createItem(\User::class, [
            'name'          => $name,
            'password'      => 'P4ssw0rd!',
            'password2'     => 'P4ssw0rd!',
            '_profiles_id'  => getItemByTypeName(\Profile::class, 'Observer', true),
            '_entities_id'  => getItemByTypeName(\Entity::class, $entity, true),
            '_is_recursive' => 0,
        ], ['password', 'password2'])->getID();
        $create_user('picturecaller', '_test_child_1');
        $visible_id = $create_user('picturevisible', '_test_child_1');
        $hidden_id  = $create_user('picturehidden', '_test_child_2');

        $this->login('picturecaller', 'P4ssw0rd!');

        // isCommandLine() makes Session::canViewAllEntities() true under PHPUnit:
        // simulate a web request so that the entity restriction applies
        $GLOBALS['GLPI_IS_COMMAND_LINE'] = false;
        try {
            $this->api->call(new Request('GET', '/Administration/User/' . $visible_id . '/Picture'), function ($call) {
                $call->response->isOK();
            });
            $this->api->call(new Request('GET', '/Administration/User/username/picturevisible/Picture'), function ($call) {
                $call->response->isOK();
            });
            $this->api->call(new Request('GET', '/Administration/User/' . $hidden_id . '/Picture'), function ($call) {
                $call->response->isNotFoundError();
            });
            $this->api->call(new Request('GET', '/Administration/User/username/picturehidden/Picture'), function ($call) {
                $call->response->isNotFoundError();
            });
        } finally {
            unset($GLOBALS['GLPI_IS_COMMAND_LINE']);
        }
    }

    public function testGetUserPictureWithDuplicatedUsername(): void
    {
        global $DB;

        $this->loginWeb();
        $create_user = fn(string $name, string $entity) => $this->createItem(\User::class, [
            'name'          => $name,
            'password'      => 'P4ssw0rd!',
            'password2'     => 'P4ssw0rd!',
            '_profiles_id'  => getItemByTypeName(\Profile::class, 'Observer', true),
            '_entities_id'  => getItemByTypeName(\Entity::class, $entity, true),
            '_is_recursive' => 0,
        ], ['password', 'password2'])->getID();
        $create_user('picturecaller', '_test_child_1');

        // User names are only unique for a given authentication source:
        // the first (lowest ID) account is not visible, the second one is
        $hidden_id = $create_user('pictureduplicate', '_test_child_2');
        $DB->update(\User::getTable(), ['authtype' => \Auth::LDAP, 'auths_id' => 1], ['id' => $hidden_id]);
        $visible_id = $create_user('pictureduplicate', '_test_child_1');
        $this->assertGreaterThan($hidden_id, $visible_id);
        $this->addCustomUserPicture($visible_id, GLPI_ROOT . '/tests/fixtures/uploads/foo.png');

        $this->login('picturecaller', 'P4ssw0rd!');

        // isCommandLine() makes Session::canViewAllEntities() true under PHPUnit:
        // simulate a web request so that the entity restriction applies
        $GLOBALS['GLPI_IS_COMMAND_LINE'] = false;
        try {
            $this->api->call(new Request('GET', '/Administration/User/username/pictureduplicate/Picture'), function ($call) {
                $call->response
                    ->isOK()
                    ->content(function ($content) {
                        $this->assertEquals(file_get_contents(GLPI_ROOT . '/tests/fixtures/uploads/foo.png'), $content);
                    });
            });

            // No visible account with this name
            $DB->update(\User::getTable(), ['authtype' => \Auth::LDAP, 'auths_id' => 2], ['id' => $visible_id]);
            $DB->update('glpi_profiles_users', ['entities_id' => getItemByTypeName(\Entity::class, '_test_child_2', true)], ['users_id' => $visible_id]);
            $this->api->call(new Request('GET', '/Administration/User/username/pictureduplicate/Picture'), function ($call) {
                $call->response->isNotFoundError();
            });
        } finally {
            unset($GLOBALS['GLPI_IS_COMMAND_LINE']);
        }
    }

    public function testCreateUpdateDeleteUser()
    {
        $this->api
            ->autoTestCRUD('/Administration/User', [
                'username'  => 'testuser',
                'password'  => 'testuser',
                'password2' => 'testuser',
                'firstname' => 'Test',
                'realname'  => 'User',
            ], [
                'username'  => 'testuser2',
                'firstname' => 'Test2',
                'realname'  => 'User2',
            ]);
    }

    public function testUpdateOwnPasswordRequiresCurrentPassword()
    {
        $tu_id = getItemByTypeName('User', TU_USER, true);
        $this->login();

        $check_password = static function (string $password) use ($tu_id): bool {
            $user = new \User();
            $user->getFromDB($tu_id);
            return \Auth::checkPassword($password, $user->fields['password']);
        };

        // Missing current password: refused
        $request = new Request('PATCH', '/Administration/User/' . $tu_id);
        $request->setParameter('password', 'a new password');
        $request->setParameter('password2', 'a new password');
        $this->api->call($request, function ($call) {
            /** @var \HLAPICallAsserter $call */
            $call->response
                ->isNotOK()
                ->jsonContent(function ($content) {
                    $this->assertStringContainsString('You must input your current password.', json_encode($content));
                });
        });
        $this->assertTrue($check_password(TU_PASS));

        // Invalid current password: refused
        $request = new Request('PATCH', '/Administration/User/' . $tu_id);
        $request->setParameter('current_password', 'not the current password');
        $request->setParameter('password', 'a new password');
        $request->setParameter('password2', 'a new password');
        $this->api->call($request, function ($call) {
            /** @var \HLAPICallAsserter $call */
            $call->response
                ->isNotOK()
                ->jsonContent(function ($content) {
                    $this->assertStringContainsString('The current password does not match.', json_encode($content));
                });
        });
        $this->assertTrue($check_password(TU_PASS));

        // Valid current password: accepted
        $request = new Request('PATCH', '/Administration/User/' . $tu_id);
        $request->setParameter('current_password', TU_PASS);
        $request->setParameter('password', 'a new password');
        $request->setParameter('password2', 'a new password');
        $this->api->call($request, function ($call) {
            /** @var \HLAPICallAsserter $call */
            $call->response->isOK();
        });
        $this->assertTrue($check_password('a new password'));
    }

    public function testUpdateOtherUserPasswordWithoutCurrentPassword()
    {
        // An administrator must still be able to update the password of
        // another user without having to supply any current password.
        $this->loginWeb();
        $other_user = $this->createItem('User', [
            'name'      => 'testuser_password_update',
            'password'  => 'initial password',
            'password2' => 'initial password',
        ], ['password', 'password2']);

        $this->login();
        $request = new Request('PATCH', '/Administration/User/' . $other_user->getID());
        $request->setParameter('password', 'a new password');
        $request->setParameter('password2', 'a new password');
        $this->api->call($request, function ($call) {
            /** @var \HLAPICallAsserter $call */
            $call->response->isOK();
        });

        $user = new \User();
        $user->getFromDB($other_user->getID());
        $this->assertTrue(\Auth::checkPassword('a new password', $user->fields['password']));
    }

    public function testCreateUpdateDeleteGroup()
    {
        $this->api->autoTestCRUD('/Administration/Group');
    }

    public function testCreateUpdateDeleteProfile()
    {
        $this->api->autoTestCRUD('/Administration/Profile');
    }

    public function testCreateUpdateDeleteEntity()
    {
        $this->api
            ->autoTestCRUD('/Administration/Entity', [
                'parent' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]);
    }

    public function testMultisort()
    {
        $this->loginWeb();

        $this->createItem('User', [
            'name' => 'testuser1',
            'firstname' => 'John',
            'realname' => 'User1',
        ]);
        $this->createItem('User', [
            'name' => 'testuser2',
            'firstname' => 'Mary',
            'realname' => 'User2',
        ]);
        $this->createItem('User', [
            'name' => 'testuser3',
            'firstname' => 'John',
            'realname' => 'User3',
        ]);

        $this->login();
        $request = new Request('GET', '/Administration/User');
        $request->setParameter('filter', 'username=in=(testuser1,testuser2,testuser3)');
        $request->setParameter('sort', 'firstname,username');
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(3, $content);
                    $this->assertEquals('testuser1', $content[0]['username']);
                    $this->assertEquals('testuser3', $content[1]['username']);
                    $this->assertEquals('testuser2', $content[2]['username']);
                });
        });
        $request->setParameter('sort', 'firstname:desc,username');
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(3, $content);
                    $this->assertEquals('testuser2', $content[0]['username']);
                    $this->assertEquals('testuser1', $content[1]['username']);
                    $this->assertEquals('testuser3', $content[2]['username']);
                });
        });
    }

    public function testGetUsedManagedItems()
    {
        $this->loginWeb();

        $entity_id = $this->getTestRootEntity(true);
        $computers_id_1 = $this->createItem('Computer', [
            'name' => __FUNCTION__,
            'entities_id' => $entity_id,
            'users_id' => \Session::getLoginUserID(),
        ])->getID();
        $computers_id_2 = $this->createItem('Computer', [
            'name' => __FUNCTION__ . '_tech',
            'entities_id' => $entity_id,
            'users_id_tech' => \Session::getLoginUserID(),
        ])->getID();
        $monitors_id_1 = $this->createItem('Monitor', [
            'name' => __FUNCTION__,
            'entities_id' => $entity_id,
            'users_id' => \Session::getLoginUserID(),
        ])->getID();
        $monitors_id_2 = $this->createItem('Monitor', [
            'name' => __FUNCTION__ . '_tech',
            'entities_id' => $entity_id,
            'users_id_tech' => \Session::getLoginUserID(),
        ])->getID();

        $expected_used = [
            'Computer' => [$computers_id_1],
            'Monitor' => [$monitors_id_1],
        ];

        $expected_managed = [
            'Computer' => [$computers_id_2],
            'Monitor' => [$monitors_id_2],
        ];

        $used_endpoints = ['/Administration/User/me/UsedItem', "/Administration/User/username/" . TU_USER . "/UsedItem", "/Administration/User/" . \Session::getLoginUserID() . "/UsedItem"];
        $managed_endpoints = ['/Administration/User/me/ManagedItem', "/Administration/User/username/" . TU_USER . "/ManagedItem", "/Administration/User/" . \Session::getLoginUserID() . "/ManagedItem"];

        $this->login();
        foreach ($used_endpoints as $endpoint) {
            $this->api->call(new Request('GET', $endpoint), function ($call) use ($expected_used) {
                $call->response
                    ->isOK()
                    ->jsonContent(function ($content) use ($expected_used) {
                        $this->assertGreaterThanOrEqual(count($expected_used), count($content));
                        foreach ($expected_used as $type => $ids) {
                            $this->assertCount(count($ids), array_intersect(array_column(array_filter($content, static fn($v) => $v['_itemtype'] === $type), 'id'), $ids));
                        }
                    });
            });
        }
        foreach ($managed_endpoints as $endpoint) {
            $this->api->call(new Request('GET', $endpoint), function ($call) use ($expected_managed) {
                $call->response
                    ->isOK()
                    ->jsonContent(function ($content) use ($expected_managed) {
                        $this->assertGreaterThanOrEqual(count($expected_managed), count($content));
                        foreach ($expected_managed as $type => $ids) {
                            $this->assertCount(count($ids), array_intersect(array_column(array_filter($content, static fn($v) => $v['_itemtype'] === $type), 'id'), $ids));
                        }
                    });
            });
        }
    }

    public function testUserScope()
    {
        $this->login(api_options: ['scope' => 'api']);
        $this->api->call(new Request('GET', '/Administration/User/Me'), function ($call) {
            $call->response
                ->isAccessDenied()
                ->jsonContent(function ($content) {
                    $this->assertEquals('You do not have the required scope(s) to access this endpoint.', $content['detail']);
                });
        });
        $this->api->call(new Request('GET', '/Administration/User/Me/Emails/Default'), function ($call) {
            $call->response
                ->isAccessDenied()
                ->jsonContent(function ($content) {
                    $this->assertEquals('You do not have the required scope(s) to access this endpoint.', $content['detail']);
                });
        });
        $this->login(api_options: ['scope' => 'user']);
        $this->api->call(new Request('GET', '/Administration/User/Me'), function ($call) {
            $call->response->isOK();
        });
        $this->api->call(new Request('GET', '/Administration/User/Me/Emails/Default'), function ($call) {
            $call->response->isOK();
        });
    }

    public function testEmailScope()
    {
        $this->login(api_options: ['scope' => 'api']);
        $this->api->call(new Request('GET', '/Administration/User/me'), function ($call) {
            $call->response
                ->isAccessDenied()
                ->jsonContent(function ($content) {
                    $this->assertEquals('You do not have the required scope(s) to access this endpoint.', $content['detail']);
                });
        });
        $this->api->call(new Request('GET', '/Administration/User/me/Emails/Default'), function ($call) {
            $call->response
                ->isAccessDenied()
                ->jsonContent(function ($content) {
                    $this->assertEquals('You do not have the required scope(s) to access this endpoint.', $content['detail']);
                });
        });
        $this->login(api_options: ['scope' => 'email']);
        // Access to email scope doesn't allow broad access to current user info
        $this->api->call(new Request('GET', '/Administration/User/me'), function ($call) {
            $call->response
                ->isAccessDenied()
                ->jsonContent(function ($content) {
                    $this->assertEquals('You do not have the required scope(s) to access this endpoint.', $content['detail']);
                });
        });
        $this->api->call(new Request('GET', '/Administration/User/me/Emails/Default'), function ($call) {
            $call->response->isOK();
        });
    }

    private function assertUserPreferenceResponseOK($content)
    {
        $this->assertIsArray($content);
        // Spot check some known preferences
        $this->assertArrayHasKey('language', $content);
        $this->assertArrayHasKey('palette', $content);
        $this->assertArrayHasKey('csv_delimiter', $content);
        $this->assertArrayHasKey('refresh_view_interval', $content);
    }

    public function testGetUserPreferencesByID()
    {
        $this->login();

        $tu_id = getItemByTypeName('User', TU_USER, true);
        $this->api->call(new Request('GET', '/Administration/User/' . $tu_id . '/Preference'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertUserPreferenceResponseOK($content);
                });
        });
    }

    public function testGetUserPreferencesByUsername()
    {
        $this->login();

        $this->api->call(new Request('GET', '/Administration/User/' . TU_USER . '/Preference'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertUserPreferenceResponseOK($content);
                });
        });
    }

    public function testGetMyPreferences()
    {
        $this->login();

        $this->api->call(new Request('GET', '/Administration/User/me/Preference'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertUserPreferenceResponseOK($content);
                });
        });
    }

    public function testUpdateUserPreferencesByID()
    {
        $this->login();

        $tu_id = getItemByTypeName('User', TU_USER, true);
        $request = new Request('PATCH', '/Administration/User/' . $tu_id . '/Preference');
        $request->setParameter('palette', 'teclib');
        $request->setParameter('language', 'fr_FR');
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertUserPreferenceResponseOK($content);
                    $this->assertEquals('teclib', $content['palette']);
                    $this->assertEquals('fr_FR', $content['language']);
                });
        });
    }

    public function testUpdateUserPreferencesByUsername()
    {
        $this->login();

        $request = new Request('PATCH', '/Administration/User/' . TU_USER . '/Preference');
        $request->setParameter('palette', 'teclib');
        $request->setParameter('language', 'fr_FR');
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertUserPreferenceResponseOK($content);
                    $this->assertEquals('teclib', $content['palette']);
                    $this->assertEquals('fr_FR', $content['language']);
                });
        });
    }

    public function testUpdateMyPreferences()
    {
        $this->login();

        $request = new Request('PATCH', '/Administration/User/me/Preference');
        $request->setParameter('palette', 'teclib');
        $request->setParameter('language', 'fr_FR');
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertUserPreferenceResponseOK($content);
                    $this->assertEquals('teclib', $content['palette']);
                    $this->assertEquals('fr_FR', $content['language']);
                });
        });
    }

    public static function timelineOrderProvider(): iterable
    {
        yield 'natural' => [
            'timeline_order' => CommonITILObject::TIMELINE_ORDER_NATURAL,
            'server_default' => CommonITILObject::TIMELINE_ORDER_REVERSE,
        ];
        yield 'reverse' => [
            'timeline_order' => CommonITILObject::TIMELINE_ORDER_REVERSE,
            'server_default' => CommonITILObject::TIMELINE_ORDER_NATURAL,
        ];
    }

    #[DataProvider('timelineOrderProvider')]
    public function testUpdateMyTimelineOrderPreference(string $timeline_order, string $server_default): void
    {
        global $CFG_GLPI;

        $this->login();

        // A preference equal to the server default is reset to NULL
        $CFG_GLPI['timeline_order'] = $server_default;

        $request = new Request('PATCH', '/Administration/User/Me/Preference');
        $request->setParameter('timeline_order', $timeline_order);
        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });

        $this->api->call(new Request('GET', '/Administration/User/Me/Preference'), function ($call) use ($timeline_order) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($timeline_order) {
                    $this->assertSame($timeline_order, $content['timeline_order']);
                });
        });
    }

    public function testSearchEventLogs()
    {
        $this->loginWeb();

        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->api->call(new Request('GET', '/Administration/EventLog'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertNotEmpty($content);
                    $first = $content[0];
                    $this->assertArrayHasKey('id', $first);
                    $this->assertArrayHasKey('items_id', $first);
                    $this->assertArrayHasKey('type', $first);
                    $this->assertArrayHasKey('date', $first);
                    $this->assertArrayHasKey('service', $first);
                    $this->assertArrayHasKey('level', $first);
                    $this->assertArrayHasKey('message', $first);
                });
        });

        $_SESSION['glpiactiveprofile']['system_logs'] = 0;

        $this->api->call(new Request('GET', '/Administration/EventLog'), function ($call) {
            $call->response->isAccessDenied();
        });
    }

    public function testGetEventLogByID()
    {
        // find an existing event log ID
        global $DB;
        $eventlog_id = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => Event::getTable(),
            'LIMIT'  => 1,
        ])->current()['id'];

        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->api->call(new Request('GET', '/Administration/EventLog/' . $eventlog_id), function ($call) use ($eventlog_id) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($eventlog_id) {
                    $this->assertIsArray($content);
                    $this->assertEquals($eventlog_id, $content['id']);
                });
        });

        $_SESSION['glpiactiveprofile']['system_logs'] = 0;
        $this->api->call(new Request('GET', '/Administration/EventLog/' . $eventlog_id), function ($call) {
            $call->response->isAccessDenied();
        });
    }

    public static function crud22Provider()
    {
        return [
            ['UserCategory'],
            ['UserTitle'],
            ['ApprovalSubstitute'],
        ];
    }

    #[DataProvider('crud22Provider')]
    public function testCRUD22(string $itemtype)
    {
        $create_params = [];
        if ($itemtype === 'ApprovalSubstitute') {
            $create_params = [
                'user' => getItemByTypeName('User', TU_USER, true),
                'substitute' => getItemByTypeName('User', 'tech', true),
            ];
        }
        $this->api->autoTestCRUD(
            endpoint: '/Administration/' . $itemtype,
            create_params: $create_params,
            extra_options: ['skip_update_test' => $itemtype === 'ApprovalSubstitute']
        );
    }
}
