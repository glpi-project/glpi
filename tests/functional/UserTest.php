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

use AuthLDAP;
use Computer;
use DateInterval;
use DateTime;
use DBmysql;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Exception\ForgetPasswordException;
use Glpi\Exception\TooManyResultsException;
use Glpi\Plugin\Hooks;
use Glpi\Tests\DbTestCase;
use Group;
use Group_User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Profile_User;
use Psr\Log\LogLevel;
use RuntimeException;
use User;
use UserCategory;

use function Safe\json_decode;
use function Safe\ob_get_clean;
use function Safe\ob_start;
use function Safe\strtotime;

class UserTest extends DbTestCase
{
    public function testGenerateUserToken()
    {
        $this->login(); // must be authenticated to be able to regenerate self personal token

        $user = getItemByTypeName('User', TU_USER);
        $this->assertNull($user->fields['personal_token_date']);
        $this->assertNull($user->fields['personal_token']);

        $token = $user->getAuthToken();
        $this->assertNotEmpty($token);

        $user->getFromDB($user->getID());
        $this->assertSame($token, (new \GLPIKey())->decrypt($user->fields['personal_token']));
        $this->assertSame($_SESSION['glpi_currenttime'], $user->fields['personal_token_date']);
    }

    public function testLostPasswordInvalidMail()
    {
        $user = getItemByTypeName('User', TU_USER);
        // Test request for a password with invalid email
        $res = $user->forgetPassword('this-email-does-not-exists@example.com');
        $this->assertFalse($res);
        $this->hasPhpLogRecordThatContains(
            "Failed to find a single user for 'this-email-does-not-exists@example.com', 0 user(s) found.",
            LogLevel::WARNING
        );
    }

    public function testLostPasswordInvalidToken()
    {
        $user = getItemByTypeName('User', TU_USER);

        // Test reset password with a bad token
        $result = $user->forgetPassword($user->getDefaultEmail());
        $this->assertTrue($result);

        $this->assertTrue($user->getFromDB($user->getID()));

        $encrypted_token = $user->fields['password_forget_token'];
        $this->assertNotEmpty($encrypted_token);

        $token = (new \GLPIKey())->decrypt($encrypted_token);
        $this->assertNotEmpty($token);

        $input = [
            'password_forget_token' => $token . 'bad',
            'password'  => TU_PASS,
            'password2' => TU_PASS,
        ];
        $this->expectException(ForgetPasswordException::class);
        $user->updateForgottenPassword($input);
    }

    public function testLostPassword()
    {
        $user = getItemByTypeName('User', TU_USER);

        // Test request for a password
        $result = $user->forgetPassword($user->getDefaultEmail());
        $this->assertTrue($result);

        // Test reset password with good token
        // 1 - Refresh the in-memory instance of user and get the current password
        $this->assertTrue($user->getFromDB($user->getID()));

        $encrypted_token = $user->fields['password_forget_token'];
        $this->assertNotEmpty($encrypted_token);

        $token = (new \GLPIKey())->decrypt($encrypted_token);
        $this->assertNotEmpty($token);

        // 2 - Set a new password
        $input = [
            'password_forget_token' => $token,
            'password'  => 'NewPassword',
            'password2' => 'NewPassword',
        ];

        // 3 - check the update succeeds
        $result = $user->updateForgottenPassword($input);
        $this->assertTrue($result);
        $newHash = $user->fields['password'];

        // Test the new password was saved
        $this->assertNotSame(false, \Auth::checkPassword('NewPassword', $newHash));

        // Validates that password reset token has been removed
        $user = getItemByTypeName('User', TU_USER);
        $token = $user->fields['password_forget_token'];
        $this->assertEmpty($token);
    }

    public function testRememberMeTokenIsRevokedOnPasswordReset(): void
    {
        $user = getItemByTypeName(User::class, TU_USER);
        $this->assertNotFalse($user->getAuthToken('cookie_token', true));
        $this->assertTrue($user->forgetPassword($user->getDefaultEmail()));
        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertNotEmpty($user->fields['cookie_token']);

        $this->assertTrue($user->updateForgottenPassword([
            'password_forget_token' => (new \GLPIKey())->decrypt($user->fields['password_forget_token']),
            'password'              => 'NewPassword',
            'password2'             => 'NewPassword',
        ]));

        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertNull($user->fields['cookie_token']);
        $this->assertNull($user->fields['cookie_token_date']);
    }

    public function testRememberMeTokenIsRevokedOnlyOnPasswordUpdate(): void
    {
        $this->login();

        $user = $this->createItem(
            User::class,
            [
                'name'         => __FUNCTION__,
                'password'     => 'initial_pass',
                'password2'    => 'initial_pass',
                '_profiles_id' => 1,
            ],
            ['password', 'password2']
        );
        $this->assertNotFalse($user->getAuthToken('cookie_token', true));

        // Unrelated update
        $user = $this->updateItem(User::class, $user->getID(), ['realname' => 'Doe']);
        $this->assertNotEmpty($user->fields['cookie_token']);
        $this->assertNotEmpty($user->fields['cookie_token_date']);

        // Password update
        $user = $this->updateItem(
            User::class,
            $user->getID(),
            [
                'password'  => 'updated_pass',
                'password2' => 'updated_pass',
            ],
            ['password', 'password2']
        );
        $this->assertNull($user->fields['cookie_token']);
        $this->assertNull($user->fields['cookie_token_date']);
    }

    public function testRememberMeTokenIsRevokedOnAuthMethodChange(): void
    {
        $user = getItemByTypeName(User::class, TU_USER);
        $this->assertNotFalse($user->getAuthToken('cookie_token', true));

        // Same authentication method, nothing changes
        $this->assertTrue(User::changeAuthMethod([$user->getID()], $user->fields['authtype'], $user->fields['auths_id']));
        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertNotEmpty($user->fields['cookie_token']);

        $this->assertTrue(User::changeAuthMethod([$user->getID()], \Auth::EXTERNAL));
        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertNull($user->fields['cookie_token']);
        $this->assertNull($user->fields['cookie_token_date']);
    }

    public function testRememberMeTokenIsRevokedOnAuthSourceUpdate(): void
    {
        // The password of an external user is already empty, so it is not part of the updated fields
        $user = $this->createItem(User::class, [
            'name'     => __FUNCTION__,
            'authtype' => \Auth::LDAP,
            'auths_id' => 1,
        ]);

        $this->assertNotFalse($user->getAuthToken('cookie_token', true));
        $user = $this->updateItem(User::class, $user->getID(), ['auths_id' => 2]);
        $this->assertNull($user->fields['cookie_token']);
        $this->assertNull($user->fields['cookie_token_date']);

        $this->assertNotFalse($user->getAuthToken('cookie_token', true));
        $user = $this->updateItem(User::class, $user->getID(), ['authtype' => \Auth::EXTERNAL]);
        $this->assertNull($user->fields['cookie_token']);
        $this->assertNull($user->fields['cookie_token_date']);
    }

    public function testRememberMeTokenIsKeptOnLogin(): void
    {
        $user = getItemByTypeName(User::class, TU_USER);
        $this->assertNotFalse($user->getAuthToken('cookie_token', true));
        $this->assertTrue($user->getFromDB($user->getID()));
        $token = $user->fields['cookie_token'];
        $token_date = $user->fields['cookie_token_date'];
        $this->assertNotEmpty($token);

        $this->realLogin();

        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertSame($token, $user->fields['cookie_token']);
        $this->assertSame($token_date, $user->fields['cookie_token_date']);
    }

    public function testRememberMeTokenIsRevokedAtomicallyWithPasswordUpdate(): void
    {
        global $PLUGIN_HOOKS;

        $this->login();
        $user = getItemByTypeName(User::class, 'post-only');
        $this->assertNotFalse($user->getAuthToken('cookie_token', true));

        // Interrupt the process right after the credentials have been saved
        $hooks_backup = $PLUGIN_HOOKS[Hooks::ITEM_UPDATE] ?? null;
        $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['tester'][User::class] = static function (): void {
            throw new RuntimeException('Interrupted');
        };
        $interrupted = false;
        try {
            $user->update([
                'id'        => $user->getID(),
                'password'  => 'updated_pass',
                'password2' => 'updated_pass',
            ]);
        } catch (RuntimeException) {
            $interrupted = true;
        } finally {
            $PLUGIN_HOOKS[Hooks::ITEM_UPDATE] = $hooks_backup;
        }
        $this->assertTrue($interrupted);

        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertTrue(\Auth::checkPassword('updated_pass', $user->fields['password']));
        $this->assertNull($user->fields['cookie_token']);
        $this->assertNull($user->fields['cookie_token_date']);
    }

    public function testGetDefaultEmail()
    {
        $this->login(); // must be authenticated to update emails

        $user = new User();

        $this->assertSame('', $user->getDefaultEmail());
        $this->assertSame([], $user->getAllEmails());
        $this->assertFalse($user->isEmail('one@test.com'));

        $uid = (int) $user->add([
            'name'   => 'test_email',
            '_useremails'  => [
                'one@test.com',
            ],
        ]);
        $this->assertGreaterThan(0, $uid);
        $this->assertTrue($user->getFromDB($user->fields['id']));
        $this->assertSame('one@test.com', $user->getDefaultEmail());

        $this->assertTrue(
            $user->update([
                'id'              => $uid,
                '_useremails'     => ['two@test.com'],
                '_default_email'  => 0,
            ])
        );

        $this->assertTrue($user->getFromDB($user->fields['id']));
        $this->assertSame('two@test.com', $user->getDefaultEmail());

        $this->assertCount(2, $user->getAllEmails());
        $this->assertTrue($user->isEmail('one@test.com'));

        $tu_user = getItemByTypeName('User', TU_USER);
        $this->assertFalse($user->isEmail($tu_user->getDefaultEmail()));
    }

    public function testUpdateEmail()
    {
        $this->login(); // must be authenticated to update emails

        // Create a user with some emails
        $user1 = new User();
        $uid1 = (int) $user1->add([
            'name'   => 'test_email 1',
            '_useremails'  => [
                -1 => 'email1@test.com',
                -2 => 'email2@test.com',
                -3 => 'email3@test.com',
            ],
        ]);
        $this->assertGreaterThan(0, $uid1);

        // Emails are all attached to user 1
        $user1_email1_id = current(
            getAllDataFromTable(\UserEmail::getTable(), ['users_id' => $uid1, 'email' => 'email1@test.com'])
        )['id'] ?? 0;
        $this->assertGreaterThan(0, $user1_email1_id);

        $this->assertSame('email1@test.com', $user1->getDefaultEmail());

        $this->assertTrue($user1->getFromDB($uid1));
        $user1_emails = $user1->getAllEmails();
        asort($user1_emails);
        $this->assertEquals(
            [
                'email1@test.com',
                'email2@test.com',
                'email3@test.com',
            ],
            array_values($user1_emails)
        );

        // Create another user
        $user2 = new User();
        $uid2 = $user2->add([
            'name'   => 'test_email 2',
            '_useremails'  => [
                -1 => 'anotheremail1@test.com',
                $user1_email1_id => 'anotheremail2@test.com', // try to change email from user 1
                -3 => 'anotheremail3@test.com',
            ],
        ]);
        $this->assertGreaterThan(0, $uid2);

        // Emails are all attached to user 2
        $user2_email1_id = current(
            getAllDataFromTable(\UserEmail::getTable(), ['users_id' => $uid2, 'email' => 'anotheremail1@test.com'])
        )['id'] ?? 0;
        $this->assertGreaterThan(0, $user2_email1_id);

        $this->assertSame('anotheremail1@test.com', $user2->getDefaultEmail());

        $this->assertTrue($user2->getFromDB($uid2));
        $user2_emails = $user2->getAllEmails();
        asort($user2_emails);
        $this->assertEquals(
            [
                'anotheremail1@test.com',
                'anotheremail2@test.com',
                'anotheremail3@test.com',
            ],
            array_values($user2_emails)
        );

        // User 1 emails did not change
        $this->assertTrue($user1->getFromDB($uid1));
        $user1_emails = $user1->getAllEmails();
        asort($user1_emails);
        $this->assertEquals(
            [
                'email1@test.com',
                'email2@test.com',
                'email3@test.com',
            ],
            array_values($user1_emails)
        );

        // Update the second user
        $update = $user2->update([
            'id'     => $uid2,
            '_useremails'  => [
                $user1_email1_id => 'email1-updated@test.com', // try to change email from user 1
                $user2_email1_id => 'anotheremail1-update@test.com',
            ],
            '_default_email' => $user1_email1_id,
        ]);
        $this->assertTrue($update);

        // Emails are all attached to user 2
        $this->assertTrue($user2->getFromDB($uid2));
        $user2_emails = $user2->getAllEmails();
        asort($user2_emails);
        $this->assertEquals(
            [
                'anotheremail1-update@test.com',
                'anotheremail2@test.com',
                'anotheremail3@test.com',
                'email1-updated@test.com',
            ],
            array_values($user2_emails)
        );

        $this->assertSame('email1-updated@test.com', $user2->getDefaultEmail());

        // User 1 emails did not change
        $this->assertTrue($user1->getFromDB($uid1));
        $user1_emails = $user1->getAllEmails();
        asort($user1_emails);
        $this->assertEquals(
            [
                'email1@test.com',
                'email2@test.com',
                'email3@test.com',
            ],
            array_values($user1_emails)
        );
    }

    public function testGetFromDBbyTokenWrongField()
    {
        $user = new User();

        $res = $user->getFromDBbyToken('1485dd60301311eda2610242ac12000249aef69a', 'my_field');
        $this->assertFalse($res);
        $this->hasPhpLogRecordThatContains(
            'User::getFromDBbyToken() can only be called with $field parameter with theses values: \'personal_token\', \'api_token\'',
            LogLevel::WARNING
        );
    }

    public function testGetFromDBbyTokenNotString()
    {
        $user = new User();
        $res = $user->getFromDBbyToken(['REGEX', '.*'], 'api_token');
        $this->assertFalse($res);
        $this->hasPhpLogRecordThatContains(
            'Unexpected token value received: "string" expected, received "array".',
            LogLevel::WARNING
        );
    }

    public function testGetFromDBbyToken()
    {
        $user = new User();
        $uid = $user->add([
            'name'      => 'test_token',
            'password'  => 'test_password',
            'password2' => 'test_password',
        ]);
        $this->assertGreaterThan(0, $uid);
        $this->assertTrue($user->getFromDB($uid));

        $this->login('test_token', 'test_password'); // must be authenticated to be able to regenerate self personal token

        $token = $user->getToken($uid);
        $this->assertTrue($user->getFromDB($uid));
        $this->assertEquals(40, strlen($token));

        $user2 = new User();
        $this->assertTrue($user2->getFromDBbyToken($token));
        $this->assertSame($user->fields, $user2->fields);
    }

    public function testPrepareInputForAdd()
    {
        $this->login();
        $user = new User();

        $input = [
            'name'   => 'prepare_for_add',
        ];
        $expected = [
            'name'         => 'prepare_for_add',
            'authtype'     => 1,
            'auths_id'     => 0,
            'is_active'    => 1,
            'is_deleted'   => 0,
            'entities_id'  => 0,
            'profiles_id'  => 0,
        ];

        $this->assertSame($expected, $user->prepareInputForAdd($input));

        $input['_stop_import'] = 1;
        $this->assertFalse($user->prepareInputForAdd($input));

        $input = ['name' => 'invalid+login'];
        $this->assertFalse($user->prepareInputForAdd($input));
        $this->hasSessionMessages(ERROR, ['The login is not valid. Unable to add the user.']);

        //add same user twice
        $input = ['name' => 'new_user'];
        $this->assertGreaterThan(0, $user->add($input));
        $user = new User();
        $this->assertFalse($user->add($input));
        $this->hasSessionMessages(ERROR, ['Unable to add. The user already exists.']);

        $input = [
            'name'      => 'user_pass',
            'password'  => 'password',
            'password2' => 'nomatch',
        ];
        $this->assertFalse($user->prepareInputForAdd($input));
        $this->hasSessionMessages(ERROR, ['Error: the two passwords do not match']);

        $input = [
            'name'      => 'user_pass',
            'password'  => '',
            'password2' => 'nomatch',
        ];
        $expected = [
            'name'         => 'user_pass',
            'password2'    => 'nomatch',
            'authtype'     => 1,
            'auths_id'     => 0,
            'is_active'    => 1,
            'is_deleted'   => 0,
            'entities_id'  => 0,
            'profiles_id'  => 0,
        ];
        $this->assertSame($expected, $user->prepareInputForAdd($input));

        $input['password'] = 'nomatch';
        $expected['password'] = 'unknonwn';
        unset($expected['password2']);
        $prepared = $user->prepareInputForAdd($input);
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $prepared);
        }
        $this->assertEquals(60, strlen($prepared['password']));
        $this->assertStringStartsWith('$2y$', $prepared['password']);

        $input['password'] = 'mypass';
        $input['password2'] = 'mypass';
        $input['_extauth'] = 1;
        $expected = [
            'name'                 => 'user_pass',
            'password'             => '',
            '_extauth'             => 1,
            'authtype'             => 1,
            'auths_id'             => 0,
            'password_last_update' => $_SESSION['glpi_currenttime'],
            'is_active'            => 1,
            'is_deleted'           => 0,
            'entities_id'          => 0,
            'profiles_id'          => 0,
        ];
        $this->assertSame($expected, $user->prepareInputForAdd($input));

        // Full structure as default entity
        $input['entities_id'] = -1;
        $user_id = $user->add($input);
        $this->assertGreaterThan(0, $user_id);
        $this->assertTrue($user->getFromDB($user_id));
        $this->assertSame(null, $user->fields['entities_id']);
    }

    public static function addAuthenticationFieldsProvider(): iterable
    {
        yield 'without UPDATEAUTHENT' => [
            'can_update_authentication' => false,
            'expected'                  => [
                'authtype'       => \Auth::DB_GLPI,
                'auths_id'       => 0,
                'user_dn'        => null,
                'user_dn_hash'   => null,
                'sync_field'     => null,
                '2fa_unenforced' => 0,
            ],
        ];

        yield 'with UPDATEAUTHENT' => [
            'can_update_authentication' => true,
            'expected'                  => [
                'authtype'       => \Auth::LDAP,
                'auths_id'       => 999999,
                'user_dn'        => 'uid=forged_user,dc=example,dc=org',
                'user_dn_hash'   => md5('uid=forged_user,dc=example,dc=org'),
                'sync_field'     => 'abc',
                '2fa_unenforced' => 1,
            ],
        ];
    }

    /**
     * Create a user with all the authentication fields filled:
     * - without UPDATEAUTHENT: they are all ignored, the account is local and has no password, a warning is displayed
     * - with UPDATEAUTHENT: password, authentication source, DN, sync field and 2FA enforcement are kept
     * - in both cases: tokens and 2FA secret are ignored
     */
    #[DataProvider('addAuthenticationFieldsProvider')]
    public function testAddAuthenticationFields(bool $can_update_authentication, array $expected): void
    {
        // --- arrange ---
        $this->login('tech', 'tech');
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT + ($can_update_authentication ? User::UPDATEAUTHENT : 0);

        $authentication_input = [
            'password'       => 'newpassword',
            'password2'      => 'newpassword',
            'authtype'       => \Auth::LDAP,
            'auths_id'       => 999999,
            'user_dn'        => 'uid=forged_user,dc=example,dc=org',
            'user_dn_hash'   => md5('other'),
            'sync_field'     => 'abc',
            'api_token'      => 'plain',
            'cookie_token'   => 'plain',
            'personal_token' => 'plain',
            '2fa'            => 'plain',
            '2fa_unenforced' => 1,
        ];

        // --- act ---
        $user = $this->createItem(User::class, ['name' => __FUNCTION__] + $authentication_input, array_keys($authentication_input));

        // --- assert ---
        // Tokens and 2FA secret are never chosen by the creator of the account, whatever their rights
        $expected += ['api_token' => null, 'cookie_token' => null, 'personal_token' => null, '2fa' => null];
        foreach ($expected as $field => $value) {
            $this->assertEquals($value, $user->fields[$field], "Unexpected value for `{$field}`");
        }

        if ($can_update_authentication) {
            $this->assertTrue(\Auth::checkPassword('newpassword', $user->fields['password']));
        } else {
            $this->assertEmpty($user->fields['password']);
            $this->hasSessionMessages(WARNING, ['You are not allowed to update the following fields: password']);
        }
    }

    public function testAddKeepsAuthenticationFieldsWhenLoadedFromAuthenticationSource(): void
    {
        // --- arrange ---
        $this->login('tech', 'tech');
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT;

        $input = [
            'name'     => __FUNCTION__,
            'authtype' => \Auth::LDAP,
            'auths_id' => 999999,
            'user_dn'  => 'uid=imported_user,dc=example,dc=org',
        ];

        // `createItem()` cannot be used: `willProcessRuleRight()` must be called on the instance before the add
        $user = new User();
        $user->willProcessRuleRight();

        // --- act ---
        $user_id = $user->add($input);

        // --- assert ---
        $this->assertGreaterThan(0, (int) $user_id);
        $this->assertTrue($user->getFromDB($user_id));
        foreach (['authtype', 'auths_id', 'user_dn'] as $field) {
            $this->assertEquals($input[$field], $user->fields[$field], "Unexpected value for `{$field}`");
        }
    }

    public function testFirstPasswordOfUserCreatedWithoutPassword(): void
    {
        global $DB;

        // --- arrange ---
        $this->login('tech', 'tech');
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT;

        // A new user is needed: the existing ones already have a password
        $user = $this->createItem(User::class, ['name' => __FUNCTION__]);
        assert($user->fields['password'] === null, 'The user must not have any password yet, as they are about to define their first one.');

        // `updateItem()` cannot be used: the reset token is ignored in the update input
        $token = \bin2hex(\random_bytes(16));
        $is_token_saved = $DB->update(
            User::getTable(),
            [
                'password_forget_token'      => (new \GLPIKey())->encrypt($token),
                'password_forget_token_date' => date('Y-m-d H:i:s', strtotime('+1 day')),
            ],
            ['id' => $user->getID()]
        );
        assert($is_token_saved === true, 'The user must have a valid password initialization token.');

        // The password initialization form is used without being logged in
        $this->logout();
        $this->setCurrentTime(date('Y-m-d H:i:s'));

        // --- act ---
        $is_password_updated = (new User())->updateForgottenPassword([
            'password_forget_token' => $token,
            'password'              => 'newpassword',
            'password2'             => 'newpassword',
        ]);

        // --- assert ---
        $this->assertTrue($is_password_updated);
        $user->getFromDB($user->getID());
        $this->assertTrue(\Auth::checkPassword('newpassword', $user->fields['password']));
    }

    public function testPrepareInputForAddPdfFont(): void
    {
        global $CFG_GLPI;

        $this->login();

        $user = new User();

        $default_values = [
            'authtype'     => 1,
            'auths_id'     => 0,
            'is_active'    => 1,
            'is_deleted'   => 0,
            'entities_id'  => 0,
            'profiles_id'  => 0,
        ];

        // Valid PDF font
        $input = [
            'name'    => __FUNCTION__,
            'pdffont' => 'freesans',
        ];
        $expected = [
            'name'    => __FUNCTION__,
            'pdffont' => 'freesans',
        ] + $default_values;
        $this->assertSame($expected, $user->prepareInputForAdd($input));

        // Invalid PDF font
        $input = [
            'name'    => __FUNCTION__,
            'pdffont' => 'notavalidfont',
        ];
        $expected = [
            'name'    => __FUNCTION__,
            // pdffont is removed from the input
        ] + $default_values;
        $this->assertSame($expected, $user->prepareInputForAdd($input));
        $this->hasSessionMessages(ERROR, [
            'The following field has an incorrect value: &quot;PDF export font&quot;.',
        ]);
    }

    public function testPrepareInputForUpdatePdfFont(): void
    {
        global $CFG_GLPI;

        $this->login();

        $user = \getItemByTypeName(User::class, 'glpi');

        // Valid PDF font
        $input = [
            'id'      => $user->getID(),
            'pdffont' => 'freesans',
        ];
        $expected = $input;
        $this->assertSame($expected, $user->prepareInputForUpdate($input));

        // Invalid PDF font
        $input = [
            'id'      => $user->getID(),
            'pdffont' => 'notavalidfont',
        ];
        $expected = [
            'id'      => $user->getID(),
            // pdffont is removed from the input
        ];
        $this->assertSame($expected, $user->prepareInputForUpdate($input));
        $this->hasSessionMessages(ERROR, [
            'The following field has an incorrect value: &quot;PDF export font&quot;.',
        ]);
    }

    public static function prepareInputForTimezoneUpdateProvider()
    {
        return [
            [
                'input'     => [
                    'timezone' => 'Europe/Paris',
                ],
                'expected'  => [
                    'timezone' => 'Europe/Paris',
                ],
            ],
            [
                'input'     => [
                    'timezone' => '0',
                ],
                'expected'  => [
                    'timezone' => 'NULL',
                ],
            ],
            // check that timezone is not reset unexpectedly
            [
                'input'     => [
                    'registration_number' => 'no.1',
                ],
                'expected'  => [
                    'registration_number' => 'no.1',
                ],
            ],
        ];
    }

    #[DataProvider('prepareInputForTimezoneUpdateProvider')]
    public function testPrepareInputForUpdateTimezone(array $input, array $expected)
    {
        $this->login();
        $user = new User();
        $username = 'prepare_for_update_' . mt_rand();
        $user_id = $user->add(
            [
                'name'         => $username,
                'password'     => 'mypass',
                'password2'    => 'mypass',
                '_profiles_id' => 1,
            ]
        );
        $this->assertGreaterThan(0, (int) $user_id);

        $this->login($username, 'mypass');

        $input = ['id' => $user_id] + $input;
        $result = $user->prepareInputForUpdate($input);

        $expected = ['id' => $user_id] + $expected;
        $this->assertSame($expected, $result);
    }

    protected function prepareInputForUpdatePasswordProvider()
    {
        return [
            [
                'input'     => [
                    'password'  => 'new_pass',
                    'password2' => 'new_pass_not_match',
                ],
                'expected'  => false,
                'messages'  => [ERROR => ['Error: the two passwords do not match']],
            ],
            [
                'input'     => [
                    'password'  => 'new_pass',
                    'password2' => 'new_pass',
                ],
                'expected'  => [
                    'password_last_update' => true,
                    'password' => true,
                ],
            ],
        ];
    }

    public function testPrepareInputForUpdatePassword()
    {
        $this->login();

        $data = $this->prepareInputForUpdatePasswordProvider();
        foreach ($data as $row) {
            $input = $row['input'];
            $expected = $row['expected'];
            $messages = $row['messages'] ?? null;

            $user = new User();
            $username = 'prepare_for_update_' . mt_rand();
            $user_id = $user->add(
                [
                    'name' => $username,
                    'password' => 'initial_pass',
                    'password2' => 'initial_pass',
                    '_profiles_id' => 1,
                ]
            );
            $this->assertGreaterThan(0, (int) $user_id);

            $this->login($username, 'initial_pass');

            $input = ['id' => $user_id] + $input;
            $result = $user->prepareInputForUpdate($input);

            if (null !== $messages) {
                $this->assertSame($messages, $_SESSION['MESSAGE_AFTER_REDIRECT']);
                $_SESSION['MESSAGE_AFTER_REDIRECT'] = []; //reset
            }

            if (false === $expected) {
                $this->assertSame($expected, $result);
                return;
            }

            if (array_key_exists('password', $expected) && true === $expected['password']) {
                // password_hash result is unpredictable, so we cannot test its exact value
                $this->assertArrayHasKey('password', $result);
                $this->assertNotEmpty($result['password']);

                unset($expected['password']);
                unset($result['password']);
            }

            $expected = ['id' => $user_id] + $expected;
            if (array_key_exists('password_last_update', $expected) && true === $expected['password_last_update']) {
                // $_SESSION['glpi_currenttime'] was reset on login, value cannot be provided by test provider
                $expected['password_last_update'] = $_SESSION['glpi_currenttime'];
            }

            $this->assertSame($expected, $result);
        }
    }

    public function testPrepareInputForUpdateSensitiveFields(): void
    {
        $users_passwords = [
            TU_USER     => TU_PASS,
            'glpi'      => 'glpi',
            'tech'      => 'tech',
            'normal'    => 'normal',
            'post-only' => 'postonly',
        ];

        $users_matrix = [
            TU_USER => [
                TU_USER     => true,
                'glpi'      => true,
                'tech'      => true,
                'normal'    => true,
                'post-only' => true,
            ],
            'glpi' => [
                TU_USER     => true,
                'glpi'      => true,
                'tech'      => true,
                'normal'    => true,
                'post-only' => true,
            ],
            'tech' => [
                TU_USER     => false,
                'glpi'      => false,
                'tech'      => true,
                'normal'    => false, // has some more rights somewhere
                'post-only' => true,
            ],
            'normal' => [
                TU_USER     => false,
                'glpi'      => false,
                'tech'      => false,
                'normal'    => true,
                'post-only' => true,
            ],
            'post-only' => [
                TU_USER     => false,
                'glpi'      => false,
                'tech'      => false,
                'normal'    => false,
                'post-only' => true,
            ],
        ];

        $inputs = [
            'api_token'             => \bin2hex(\random_bytes(16)),
            '_reset_api_token'      => true,
            'cookie_token'          => \bin2hex(\random_bytes(16)),
            'personal_token'        => \bin2hex(\random_bytes(16)),
            '_reset_personal_token' => true,
            '_useremails'           => ['test1@example.com', 'test2@example.com'],
            '_emails'               => ['test1@example.com', 'test2@example.com'],
            'is_active'             => false,
            'is_deleted'            => true,
            'name'                  => 'renamed_user',
        ];

        // Changing the tokens of another user also requires the `User::UPDATEAUTHENT` right
        $token_keys = ['api_token', '_reset_api_token', 'cookie_token', 'personal_token', '_reset_personal_token'];
        $users_with_updateauthent = [TU_USER, 'glpi'];

        foreach ($users_matrix as $login => $targer_users_names) {
            $this->login($login, $users_passwords[$login]);

            foreach ($targer_users_names as $target_user_name => $can_update_user) {
                $target_user = \getItemByTypeName(User::class, $target_user_name);

                foreach ($inputs as $key => $value) {
                    $can = $can_update_user
                        && (!in_array($key, $token_keys, true) || $login === $target_user_name || in_array($login, $users_with_updateauthent, true));

                    $output = $target_user->prepareInputForUpdate(['id' => $target_user->getID(), $key => $value]);
                    if (is_array($output)) {
                        $this->assertEquals($can, \array_key_exists($key, $output), "Unexpected result for `{$key}` of `{$target_user_name}` updated by `{$login}`");
                    } else {
                        $this->assertFalse($can, "`{$login}` must be able to update `{$key}` of `{$target_user_name}`");
                        $this->assertFalse($output);
                        $this->hasSessionMessages(ERROR, [
                            sprintf(
                                __('You are not allowed to update the following fields: %s'),
                                $key
                            ),
                        ]);
                    }
                }
            }
        }

        // Filtering of sensitive fields is not done if no session is active (cron case)
        $this->logout();
        foreach ([TU_USER, 'glpi', 'tech', 'normal', 'post-only'] as $target_user_name) {
            $target_user = \getItemByTypeName(User::class, $target_user_name);

            foreach ($inputs as $key => $value) {
                $output = $target_user->prepareInputForUpdate(['id' => $target_user->getID(), $key => $value]);
                $this->assertEquals(true, \array_key_exists($key, $output));
            }
        }
    }

    public function testPrepareInputForUpdatePasswordForgetTokenTypeJuggling(): void
    {
        global $DB;

        $this->expectOutputString(str_repeat('An error occurred during password update' . PHP_EOL, 10));

        $target_user = \getItemByTypeName(User::class, 'glpi');
        $token = \bin2hex(\random_bytes(16));
        $this->assertTrue(
            $DB->update(
                User::getTable(),
                [
                    'password_forget_token'      => (new \GLPIKey())->encrypt($token),
                    'password_forget_token_date' => date('Y-m-d H:i:s', strtotime('+1 day')),
                ],
                ['id' => $target_user->getID()]
            )
        );
        $this->assertTrue($target_user->getFromDB($target_user->getID()));

        $password_input = [
            'id'        => $target_user->getID(),
            'password'  => 'Takeover-2026!',
            'password2' => 'Takeover-2026!',
        ];

        // A less privileged user must not be able to change the password with a non-matching token,
        // whatever its type (JSON payloads of the API keep native types).
        $this->login('tech', 'tech');
        foreach ([true, 1, '', 'wrong-token', [$token]] as $forged_token) {
            $output = $target_user->prepareInputForUpdate($password_input + ['password_forget_token' => $forged_token]);
            $this->assertFalse($output, 'Token ' . var_export($forged_token, true) . ' must be refused');
            $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
        }

        // A non-numeric ID must not be considered as the ID of the logged-in user.
        $output = $target_user->prepareInputForUpdate(['id' => true] + $password_input);
        $this->assertFalse($output, 'ID `true` must not match the logged-in user');
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];

        // Without session (password reset form), only the exact token is accepted.
        $this->logout();
        $_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
        foreach ([true, 1, '', 'wrong-token'] as $forged_token) {
            $output = $target_user->prepareInputForUpdate($password_input + ['password_forget_token' => $forged_token]);
            $this->assertFalse($output, 'Token ' . var_export($forged_token, true) . ' must be refused');
            $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
        }
        $output = $target_user->prepareInputForUpdate($password_input + ['password_forget_token' => $token]);
        $this->assertIsArray($output);
        $this->assertTrue(\Auth::checkPassword('Takeover-2026!', $output['password']));
    }

    /**
     * Change the password of another user:
     * - without UPDATEAUTHENT: refused
     * - with UPDATEAUTHENT: accepted
     */
    public function testUpdatePasswordOfAnotherUser(): void
    {
        // --- arrange ---
        // Displayed once, by the refused update
        $this->expectOutputString('An error occurred during password update' . PHP_EOL);

        $this->login('tech', 'tech');
        $target_user = \getItemByTypeName(User::class, 'post-only');
        assert($target_user->currentUserHaveMoreRightThan($target_user->getID()), 'The technician must have more rights than the target user, so that only the right to update the authentication can block the password change.');
        $input = [
            'id'        => $target_user->getID(),
            'password'  => 'newpassword',
            'password2' => 'newpassword',
        ];

        // Without the right to update the authentication
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT;

        // --- act + assert ---
        $this->assertFalse($target_user->prepareInputForUpdate($input));

        // --- arrange ---
        // With the right to update the authentication
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT + User::UPDATEAUTHENT;

        // --- act ---
        $output = $target_user->prepareInputForUpdate($input);

        // --- assert ---
        $this->assertIsArray($output);
        $this->assertTrue(\Auth::checkPassword('newpassword', $output['password']));
    }

    /**
     * regenerate self token and token of another user:
     * - own token, without UPDATEAUTHENT: accepted
     * - token of another user, without UPDATEAUTHENT: ignored
     * - token of another user, with UPDATEAUTHENT: accepted
     */
    public function testRegenerateApiToken(): void
    {
        // --- arrange ---
        $this->login('tech', 'tech');
        $own_user = \getItemByTypeName(User::class, 'tech');
        $target_user = \getItemByTypeName(User::class, 'post-only');
        assert($target_user->currentUserHaveMoreRightThan($target_user->getID()), 'The technician must have more rights than the target user, so that only the right to update the authentication can block the token regeneration.');
        $input = ['id' => $target_user->getID(), '_regenerate_api_token' => true];

        // Without the right to update the authentication
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT;

        // --- act ---
        $target_output = $target_user->prepareInputForUpdate($input);
        $own_output = $own_user->prepareInputForUpdate(['id' => $own_user->getID(), '_regenerate_api_token' => true]);

        // --- assert ---
        $this->assertIsArray($target_output);
        $this->assertArrayNotHasKey('api_token', $target_output);
        // Own token can still be regenerated without this right
        $this->assertIsArray($own_output);
        $this->assertNotEmpty($own_output['api_token'] ?? null);

        // --- arrange ---
        // With the right to update the authentication
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT + User::UPDATEAUTHENT;

        // --- act ---
        $target_output = $target_user->prepareInputForUpdate($input);

        // --- assert ---
        $this->assertIsArray($target_output);
        $this->assertNotEmpty($target_output['api_token'] ?? null);
    }

    public function testPrepareInputForUpdateUnchangedProtectedFields(): void
    {
        $this->login('tech', 'tech');
        $target_user = \getItemByTypeName(User::class, 'glpi');

        // Empty or unchanged values of protected fields are silently ignored (`end_date` and `api_token` are NULL,
        // `is_active` is 1)...
        foreach (['end_date' => false, 'api_token' => 0, 'is_active' => true] as $key => $value) {
            $output = $target_user->prepareInputForUpdate(['id' => $target_user->getID(), $key => $value]);
            $this->assertIsArray($output, "Unchanged `{$key}` must not block the update");
            $this->assertArrayNotHasKey($key, $output);
        }

        // ... but an actual change is refused.
        $output = $target_user->prepareInputForUpdate(['id' => $target_user->getID(), 'is_active' => false]);
        $this->assertFalse($output);
        $this->hasSessionMessages(ERROR, ['You are not allowed to update the following fields: is_active']);
    }

    public function testPrepareInputForUpdate2fa(): void
    {
        $this->login('glpi', 'glpi');

        $target_user = \getItemByTypeName(User::class, 'tech');
        $update_input = ['id' => $target_user->getID(), '2fa' => \bin2hex(\random_bytes(16)), '2fa_unenforced' => 1];

        // Admin with `User::UPDATEAUTHENT` right can change `2fa`/`2fa_unenforced` fields
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT + User::UPDATEAUTHENT;
        $output = $target_user->prepareInputForUpdate($update_input);
        $this->assertArrayHasKey('2fa', $update_input);
        $this->assertArrayHasKey('2fa_unenforced', $update_input);
        $this->assertSame($update_input['2fa'], $output['2fa']);
        $this->assertSame($update_input['2fa_unenforced'], $output['2fa_unenforced']);

        // Admin without `User::UPDATEAUTHENT` right cannot change `2fa`/`2fa_unenforced` fields
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT;
        $output = $target_user->prepareInputForUpdate($update_input);
        $this->assertFalse($output);
        $this->hasSessionMessages(ERROR, ['You are not allowed to update the following fields: 2fa']);

        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT;
        $output = $target_user->prepareInputForUpdate(['id' => $target_user->getID(), '2fa_unenforced' => 1]);
        $this->assertFalse($output);
        $this->hasSessionMessages(ERROR, ['You are not allowed to update the following fields: 2fa_unenforced']);

        // User with lower privileges cannot change the `2fa`/`2fa_unenforced` fields,
        // even when having the `User::UPDATEAUTHENT` right
        $this->login('tech', 'tech');
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT + User::UPDATEAUTHENT;
        $target_user = \getItemByTypeName(User::class, 'glpi');
        $output = $target_user->prepareInputForUpdate(['id' => $target_user->getID(), '2fa' => \bin2hex(\random_bytes(16))]);
        $this->assertFalse($output);
        $this->hasSessionMessages(ERROR, ['You are not allowed to update the following fields: 2fa']);
        $output = $target_user->prepareInputForUpdate(['id' => $target_user->getID(), '2fa_unenforced' => 1]);
        $this->assertFalse($output);
        $this->hasSessionMessages(ERROR, ['You are not allowed to update the following fields: 2fa_unenforced']);
    }

    public function testPrepareInputForUpdateAuthTypeWithSession(): void
    {
        $this->login();

        $target_user = \getItemByTypeName(User::class, 'glpi');

        // Check with right to update auth method
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT + User::UPDATEAUTHENT;
        $output = $target_user->prepareInputForUpdate(['id' => $target_user->getID(), 'authtype' => \Auth::EXTERNAL]);
        $this->assertArrayHasKey('authtype', $output);
        $this->assertEquals(\Auth::EXTERNAL, $output['authtype']);

        // Check without right to update auth method
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT;
        $output = $target_user->prepareInputForUpdate(['id' => $target_user->getID(), 'authtype' => \Auth::EXTERNAL]);
        $this->assertArrayNotHasKey('authtype', $output);
    }

    public function testUpdateOwnMfaEnforcement(): void
    {
        $user = \getItemByTypeName(User::class, 'post-only');

        $this->login('post-only', 'postonly');

        $this->assertFalse($user->update(['id' => $user->getID(), '2fa_unenforced' => 1]));
        $this->hasSessionMessages(ERROR, ['You are not allowed to update the following fields: 2fa_unenforced']);
        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertSame(0, $user->fields['2fa_unenforced']);

        // Unchanged values are ignored and do not prevent the update of other fields
        $this->assertTrue($user->update([
            'id'             => $user->getID(),
            '2fa_unenforced' => 0,
            'realname'       => 'Self-Service',
        ]));
        $this->assertSame('Self-Service', $user->fields['realname']);

        // A user allowed to manage users authentication can still update it on their own account
        $admin = \getItemByTypeName(User::class, 'glpi');
        $this->login();
        $this->assertTrue($admin->update(['id' => $admin->getID(), '2fa_unenforced' => 1]));
        $this->assertSame(1, $admin->fields['2fa_unenforced']);

        // Updates resulting from an authentication process (e.g. LDAP synchronisation at login) are not filtered,
        // even if a session of the same user is still open
        $this->login('post-only', 'postonly');
        $user->willProcessRuleRight();
        $this->assertTrue($user->update(['id' => $user->getID(), '2fa_unenforced' => 1]));
        $this->assertSame(1, $user->fields['2fa_unenforced']);
    }

    public function testUpdateWithAuthorizationRulesInput(): void
    {
        global $DB;

        $group = $this->createItem(Group::class, ['name' => __FUNCTION__, 'entities_id' => 0, 'is_recursive' => 1]);
        $user = \getItemByTypeName(User::class, 'post-only');

        // Make the user a directory user, so the `_groups` input would reach the directory groups synchronisation
        $ldap = $this->createItem(AuthLDAP::class, [
            'name'        => __FUNCTION__,
            'is_active'   => 1,
            'basedn'      => 'ou=people,dc=example,dc=org',
            'login_field' => 'uid',
        ]);
        $this->login('post-only', 'postonly');

        $this->assertTrue($DB->update(
            User::getTable(),
            ['authtype' => \Auth::LDAP, 'auths_id' => $ldap->getID()],
            ['id' => $user->getID()]
        ));
        $this->assertTrue($user->getFromDB($user->getID()));

        // Groups that authorization rules or directory would assign must not be accepted from a user input
        // (`_blank_picture` only prevents an attempt to fetch the picture from the directory)
        $this->assertTrue($user->update([
            'id'             => $user->getID(),
            '_ldap_rules'    => ['groups_id' => [$group->getID()]],
            '_groups'        => [$group->getID()],
            'groups_id'      => $group->getID(),
            '_blank_picture' => 1,
        ]));
        $this->assertFalse(Group_User::isUserInGroup($user->getID(), $group->getID()));
        $this->assertSame(0, $user->fields['groups_id']);

        // Groups resulting from the authorization rules processing are still applied
        $this->logout();
        $user->willProcessRuleRight();
        $this->assertTrue($user->update([
            'id'             => $user->getID(),
            '_ldap_rules'    => ['groups_id' => [$group->getID()]],
            '_blank_picture' => 1,
        ]));
        $this->assertTrue(Group_User::isUserInGroup($user->getID(), $group->getID()));
    }

    public function testPrepareInputForUpdateAuthLinkFields(): void
    {
        $this->login();

        $target_user = \getItemByTypeName(User::class, 'glpi');
        $input = [
            'id'           => $target_user->getID(),
            'auths_id'     => 3,
            'sync_field'   => 'abcdef',
            'user_dn'      => 'cn=someone,dc=example,dc=org',
            'user_dn_hash' => md5('cn=someone,dc=example,dc=org'),
        ];

        // Check with right to update the authentication
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT + User::UPDATEAUTHENT;
        $output = $target_user->prepareInputForUpdate($input);
        foreach (['auths_id', 'sync_field', 'user_dn'] as $field) {
            $this->assertSame($input[$field], $output[$field]);
        }

        // Check without right to update the authentication
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT;
        $output = $target_user->prepareInputForUpdate($input);
        foreach (['auths_id', 'sync_field', 'user_dn', 'user_dn_hash'] as $field) {
            $this->assertArrayNotHasKey($field, $output);
        }

        // Backend routines (no session) can still update them
        $this->logout();
        $output = $target_user->prepareInputForUpdate($input);
        foreach (['auths_id', 'sync_field', 'user_dn'] as $field) {
            $this->assertSame($input[$field], $output[$field]);
        }
    }



    public function testPrepareInputForUpdateAuthTypeAsSystemRoutine(): void
    {
        $target_user = \getItemByTypeName(User::class, 'glpi');

        // Check without right to update auth method
        $_SESSION['glpiactiveprofile']['user'] = 0;
        $output = $target_user->prepareInputForUpdate(['id' => $target_user->getID(), 'authtype' => \Auth::EXTERNAL]);
        $this->assertArrayHasKey('authtype', $output);
        $this->assertEquals(\Auth::EXTERNAL, $output['authtype']);
    }

    public function testPost_addItem()
    {
        $this->login();
        $this->setEntity('_test_root_entity', true);
        $eid = getItemByTypeName('Entity', '_test_root_entity', true);

        $user = new User();
        ;

        //user with a profile
        $pid = getItemByTypeName('Profile', 'Technician', true);
        $uid = (int) $user->add([
            'name'         => 'create_user',
            '_profiles_id' => $pid,
        ]);
        $this->assertGreaterThan(0, $uid);

        $this->assertTrue($user->getFromDB($uid));
        $this->assertSame('create_user', $user->fields['name']);
        $this->assertSame(0, $user->fields['profiles_id']);

        $puser = new Profile_User();
        $this->assertTrue($puser->getFromDBByCrit(['users_id' => $uid]));
        $this->assertSame($pid, $puser->fields['profiles_id']);
        $this->assertSame($eid, $puser->fields['entities_id']);
        $this->assertSame(0, $puser->fields['is_recursive']);
        $this->assertSame(0, $puser->fields['is_dynamic']);

        $pid = (int) \Profile::getDefault();
        $this->assertGreaterThan(0, $pid);

        //user without a profile (will take default one)
        $uid2 = (int) $user->add([
            'name' => 'create_user2',
        ]);
        $this->assertGreaterThan(0, $uid2);

        $this->assertTrue($user->getFromDB($uid2));
        $this->assertSame('create_user2', $user->fields['name']);
        $this->assertSame(0, $user->fields['profiles_id']);

        $puser = new Profile_User();
        $this->assertTrue($puser->getFromDBByCrit(['users_id' => $uid2]));
        $this->assertSame($pid, $puser->fields['profiles_id']);
        $this->assertSame($eid, $puser->fields['entities_id']);
        $this->assertSame(0, $puser->fields['is_recursive']);
        $this->assertSame(1, $puser->fields['is_dynamic']);

        //user with entity not recursive
        $eid2 = (int) getItemByTypeName('Entity', '_test_child_1', true);
        $this->assertGreaterThan(0, $eid2);
        $uid3 = (int) $user->add([
            'name'         => 'create_user3',
            '_entities_id' => $eid2,
        ]);
        $this->assertGreaterThan(0, $uid3);

        $this->assertTrue($user->getFromDB($uid3));
        $this->assertSame('create_user3', $user->fields['name']);

        $puser = new Profile_User();
        $this->assertTrue($puser->getFromDBByCrit(['users_id' => $uid3]));
        $this->assertSame($pid, $puser->fields['profiles_id']);
        $this->assertSame($eid2, $puser->fields['entities_id']);
        $this->assertSame(0, $puser->fields['is_recursive']);
        $this->assertSame(1, $puser->fields['is_dynamic']);

        //user with entity recursive
        $uid4 = $user->add([
            'name'            => 'create_user4',
            '_entities_id'    => $eid2,
            '_is_recursive'   => 1,
        ]);
        $this->assertGreaterThan(0, $uid4);

        $this->assertTrue($user->getFromDB($uid4));
        $this->assertSame('create_user4', $user->fields['name']);

        $puser = new Profile_User();
        $this->assertTrue($puser->getFromDBByCrit(['users_id' => $uid4]));
        $this->assertSame($pid, $puser->fields['profiles_id']);
        $this->assertSame($eid2, $puser->fields['entities_id']);
        $this->assertSame(1, $puser->fields['is_recursive']);
        $this->assertSame(1, $puser->fields['is_dynamic']);
    }

    public function testClone()
    {
        $this->login();

        $user = new User();
        ;

        // Create user with profile
        $uid = $user->add([
            'name'         => 'create_user',
            '_profiles_id' => (int) getItemByTypeName('Profile', 'Self-Service', true),
        ]);
        $this->assertGreaterThan(0, $uid);

        $this->setEntity('_test_root_entity', true);

        $date = date('Y-m-d H:i:s');
        $_SESSION['glpi_currenttime'] = $date;

        // Add authorizations
        $puser = new Profile_User();
        $this->assertGreaterThan(
            0,
            $puser->add([
                'users_id'      => $uid,
                'profiles_id'   => (int) getItemByTypeName('Profile', 'Technician', true),
                'entities_id'   => (int) getItemByTypeName('Entity', '_test_child_1', true),
                'is_recursive'  => 0,
            ])
        );

        $this->assertGreaterThan(
            0,
            $puser->add([
                'users_id'      => $uid,
                'profiles_id'   => (int) getItemByTypeName('Profile', 'Admin', true),
                'entities_id'   => (int) getItemByTypeName('Entity', '_test_child_2', true),
                'is_recursive'  => 1,
            ])
        );

        $puser_original = $puser->find(['users_id' => $uid]);

        // Test item cloning
        $added = $user->clone();
        $this->assertGreaterThan(0, (int) $added);

        $clonedUser = new User();
        $this->assertTrue($clonedUser->getFromDB($added));

        $fields = $user->fields;

        // Check the values. Id and dates must be different, everything else must be equal
        foreach ($fields as $k => $v) {
            switch ($k) {
                case 'id':
                    $this->assertNotEquals($user->getField($k), $clonedUser->getField($k));
                    break;
                case 'date_mod':
                case 'date_creation':
                    $dateClone = new DateTime($clonedUser->getField($k));
                    $expectedDate = new DateTime($date);
                    $this->assertEquals($expectedDate, $dateClone);
                    break;
                case 'name':
                    $this->assertSame("create_user-copy", $clonedUser->getField($k));
                    break;
                default:
                    $this->assertEquals($user->getField($k), $clonedUser->getField($k));
            }
        }

        // Check authorizations
        foreach ($puser_original as $row) {
            $this->assertTrue($puser->getFromDBByCrit([
                'users_id'      => $added,
                'profiles_id'   => $row['profiles_id'],
                'entities_id'   => $row['entities_id'],
                'is_recursive'  => $row['is_recursive'],
                'is_dynamic'    => $row['is_dynamic'],
            ]));
        }
    }

    public function testCloneDoesNotEscalatePrivileges(): void
    {
        // A Technician cloning a Super-Admin user must not inherit Super-Admin rights
        $this->login('tech', 'tech');

        $source = getItemByTypeName('User', 'glpi');
        $this->assertInstanceOf(User::class, $source);

        $puser = new Profile_User();
        $this->assertTrue($puser->getFromDBByCrit([
            'users_id'    => $source->getID(),
            'profiles_id' => getItemByTypeName('Profile', 'Super-Admin', true),
        ]));

        $cloned_id = $source->clone();
        $this->assertGreaterThan(0, (int) $cloned_id);

        // The clone must not have inherited the Super-Admin authorization,
        // since the Technician performing the clone could not grant it directly.
        $this->assertFalse($puser->getFromDBByCrit([
            'users_id'    => $cloned_id,
            'profiles_id' => getItemByTypeName('Profile', 'Super-Admin', true),
        ]));
    }

    public function testCloneStillCopiesAuthorizedProfiles(): void
    {
        $this->login();

        $user = $this->createItem(User::class, ['name' => 'clone_source_technician']);

        $puser = $this->createItem(Profile_User::class, [
            'users_id'    => $user->getID(),
            'profiles_id' => getItemByTypeName('Profile', 'Technician', true),
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);

        $cloned_id = $user->clone();
        $this->assertGreaterThan(0, (int) $cloned_id);

        $this->assertTrue($puser->getFromDBByCrit([
            'users_id'    => $cloned_id,
            'profiles_id' => getItemByTypeName('Profile', 'Technician', true),
        ]));
    }

    public function testCloneDoesNotEscalateAuthorizationAcrossEntities(): void
    {
        $this->login();

        // A technician authorized only (non-recursively) on _test_root_entity.
        $this->createItem(User::class, [
            'name'         => 'clone_restricted_technician',
            '_profiles_id' => getItemByTypeName('Profile', 'Technician', true),
            '_entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);

        // The user to clone is authorized in a child entity the technician has no access to.
        $source = $this->createItem(User::class, ['name' => 'clone_source_other_entity']);
        $puser = $this->createItem(Profile_User::class, [
            'users_id'    => $source->getID(),
            'profiles_id' => getItemByTypeName('Profile', 'Technician', true),
            'entities_id' => getItemByTypeName('Entity', '_test_child_1', true),
        ]);

        $this->login('clone_restricted_technician');

        $cloned_id = $source->clone();
        $this->assertGreaterThan(0, (int) $cloned_id);

        // The clone must not have inherited the authorization on an entity
        // the technician performing the clone had no access to.
        $this->assertFalse($puser->getFromDBByCrit([
            'users_id'    => $cloned_id,
            'entities_id' => getItemByTypeName('Entity', '_test_child_1', true),
        ]));
    }

    public function testCloneStillCopiesAuthorizedGroupMembership(): void
    {
        $this->login();

        $user = $this->createItem(User::class, ['name' => 'clone_source_with_group']);

        $group = $this->createItem(Group::class, [
            'name'        => 'clone_group_in_scope',
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);

        $gu = $this->createItem(Group_User::class, [
            'users_id'  => $user->getID(),
            'groups_id' => $group->getID(),
        ]);

        $cloned_id = $user->clone();
        $this->assertGreaterThan(0, (int) $cloned_id);

        $this->assertTrue($gu->getFromDBByCrit(['users_id' => $cloned_id, 'groups_id' => $group->getID()]));
    }

    public function testCloneDoesNotEscalateGroupMembership(): void
    {
        $this->login();

        // A technician authorized only (non-recursively) on _test_root_entity.
        $this->createItem(User::class, [
            'name'         => 'clone_restricted_technician_group',
            '_profiles_id' => getItemByTypeName('Profile', 'Technician', true),
            '_entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);

        // The user to clone belongs to a group defined in a child entity the technician has no access to.
        $source = $this->createItem(User::class, ['name' => 'clone_source_group_other_entity']);
        $group = $this->createItem(Group::class, [
            'name'        => 'clone_group_other_entity',
            'entities_id' => getItemByTypeName('Entity', '_test_child_1', true),
        ]);
        $gu = $this->createItem(Group_User::class, [
            'users_id'  => $source->getID(),
            'groups_id' => $group->getID(),
        ]);

        $this->login('clone_restricted_technician_group');

        $cloned_id = $source->clone();
        $this->assertGreaterThan(0, (int) $cloned_id);

        // The clone must not have inherited membership in a group defined
        // in an entity the technician performing the clone had no access to.
        $this->assertFalse($gu->getFromDBByCrit(['users_id' => $cloned_id, 'groups_id' => $group->getID()]));
    }

    public function testCloneDoesNotCopyLdapFields(): void
    {
        $this->login();

        $user = new User();
        $uid = $user->add([
            'name'       => 'ldap_user_to_clone',
            'user_dn'    => 'uid=ldap_user_to_clone,ou=people,dc=example,dc=com',
            'sync_field' => 'ldap_user_to_clone',
        ]);
        $this->assertGreaterThan(0, $uid);
        $this->assertTrue($user->getFromDB($uid));

        $this->assertNotEmpty($user->fields['user_dn']);
        $this->assertNotEmpty($user->fields['user_dn_hash']);
        $this->assertNotEmpty($user->fields['sync_field']);

        $cloned_id = $user->clone();
        $this->assertGreaterThan(0, (int) $cloned_id);

        $cloned_user = new User();
        $this->assertTrue($cloned_user->getFromDB($cloned_id));

        $this->assertEmpty($cloned_user->fields['user_dn']);
        $this->assertEmpty($cloned_user->fields['user_dn_hash']);
        $this->assertEmpty($cloned_user->fields['sync_field']);
    }

    /**
     * Clone a user that has a password:
     * - without UPDATEAUTHENT: the password is not copied, no message is displayed
     * - with UPDATEAUTHENT: the password is copied
     */
    public function testClonedUserPassword(): void
    {
        // --- arrange ---
        $this->login();

        // A dedicated user is created to not depend on the rights of the existing ones
        $source = $this->createItem(User::class, [
            'name'      => 'clone_source_with_password',
            'password'  => 'newpassword',
            'password2' => 'newpassword',
        ], ['password', 'password2']);
        assert(\Auth::checkPassword('newpassword', $source->fields['password']), 'The user to clone must have a password, otherwise there is nothing to copy.');

        $this->login('tech', 'tech');

        // Without the right to update the authentication
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT;

        // --- act ---
        $clone = User::getById($source->clone());

        // --- assert ---
        // The password is silently not copied
        $this->assertInstanceOf(User::class, $clone);
        $this->assertEmpty($clone->fields['password']);
        $this->hasNoSessionMessages([WARNING, ERROR]);

        // --- arrange ---
        // With the right to update the authentication
        $_SESSION['glpiactiveprofile']['user'] = \ALLSTANDARDRIGHT + User::UPDATEAUTHENT;

        // --- act ---
        $clone = User::getById($source->clone());

        // --- assert ---
        $this->assertInstanceOf(User::class, $clone);
        $this->assertSame($source->fields['password'], $clone->fields['password']);
    }

    public function testGetFromDBbyDn()
    {
        $user = new User();
        ;
        $dn = 'user=user_with_dn,dc=test,dc=glpi-project,dc=org';

        $uid = $user->add([
            'name'      => 'user_with_dn',
            'user_dn'   => $dn,
        ]);
        $this->assertGreaterThan(0, $uid);

        $this->assertTrue($user->getFromDBbyDn($dn));
        $this->assertSame($uid, $user->fields['id']);
        $this->assertSame('user_with_dn', $user->fields['name']);
    }

    public function testGetFromDBbySyncField()
    {
        $user = new User();
        ;
        $sync_field = 'abc-def-ghi';

        $uid = $user->add([
            'name'         => 'user_with_syncfield',
            'sync_field'   => $sync_field,
        ]);

        $this->assertGreaterThan(0, $uid);

        $this->assertTrue($user->getFromDBbySyncField($sync_field));
        $this->assertSame($uid, $user->fields['id']);
        $this->assertSame('user_with_syncfield', $user->fields['name']);
    }

    public function testGetFromDBbyName()
    {
        $user = new User();
        ;
        $name = 'user_with_name';

        $uid = $user->add([
            'name' => $name,
        ]);

        $this->assertGreaterThan(0, $uid);

        $this->assertTrue($user->getFromDBbyName($name));
        $this->assertSame($uid, $user->fields['id']);
    }

    public function testGetFromDBbyNameAndAuth()
    {
        $user = new User();
        ;
        $name = 'user_with_auth';

        $uid = $user->add([
            'name'      => $name,
            'authtype'  => \Auth::DB_GLPI,
            'auths_id'  => 12,
        ]);

        $this->assertGreaterThan(0, $uid);

        $this->assertTrue($user->getFromDBbyNameAndAuth($name, \Auth::DB_GLPI, 12));
        $this->assertSame($uid, $user->fields['id']);
        $this->assertSame($name, $user->fields['name']);
    }

    public static function rawNameProvider()
    {
        return [
            [
                'input'     => ['name' => 'myname'],
                'rawname'   => 'myname',
            ], [
                'input'     => [
                    'name'      => 'anothername',
                    'realname'  => 'real name',
                ],
                'rawname'      => 'real name',
            ], [
                'input'     => [
                    'name'      => 'yet another name',
                    'firstname' => 'first name',
                ],
                'rawname'   => 'yet another name',
            ], [
                'input'     => [
                    'name'      => 'yet another one',
                    'realname'  => 'real name',
                    'firstname' => 'first name',
                ],
                'rawname'   => 'real name first name',
            ],
        ];
    }

    #[DataProvider('rawNameProvider')]
    public function testGetFriendlyName($input, $rawname)
    {
        $user = new User();
        $this->assertSame('', $user->getFriendlyName());

        $uid = $user->add($input);
        $this->assertGreaterThan(0, $uid);
        $this->assertTrue($user->getFromDB($uid));
        $this->assertSame($rawname, $user->getFriendlyName());
    }

    public function testBlankPassword()
    {
        $input = [
            'name'      => 'myname',
            'password'  => 'mypass',
            'password2' => 'mypass',
        ];

        $user = new User();
        $uid = $user->add($input);
        $this->assertGreaterThan(0, $uid);
        $this->assertTrue($user->getFromDB($uid));
        $this->assertSame('myname', $user->fields['name']);
        $this->assertEquals(60, strlen($user->fields['password']));
        $this->assertStringStartsWith('$2y$', $user->fields['password']);

        $user->blankPassword();
        $this->assertTrue($user->getFromDB($uid));
        $this->assertSame('myname', $user->fields['name']);
        $this->assertSame('', $user->fields['password']);
    }

    public function testPre_updateInDB()
    {
        $this->login();
        $user = new User();

        $uid = $user->add([
            'name' => 'preupdate_user',
        ]);
        $this->assertGreaterThan(0, $uid);
        $this->assertTrue($user->getFromDB($uid));

        $this->assertTrue($user->update([
            'id'     => $uid,
            'name'   => 'preupdate_user_edited',
        ]));
        $this->hasNoSessionMessages([ERROR, WARNING]);

        //can update with same name when id is identical
        $this->assertTrue($user->update([
            'id'     => $uid,
            'name'   => 'preupdate_user_edited',
        ]));
        $this->hasNoSessionMessages([ERROR, WARNING]);

        $this->assertGreaterThan(
            0,
            $user->add(['name' => 'do_exist'])
        );
        $this->assertTrue($user->update([
            'id'     => $uid,
            'name'   => 'do_exist',
        ]));
        $this->hasSessionMessages(ERROR, ['Unable to update login. A user already exists.']);

        $this->assertTrue($user->getFromDB($uid));
        $this->assertSame('preupdate_user_edited', $user->fields['name']);

        $this->assertTrue($user->update([
            'id'     => $uid,
            'name'   => 'in+valid',
        ]));
        $this->hasSessionMessages(ERROR, ['The login is not valid. Unable to update login.']);
    }

    public function testGetIdByName()
    {
        $user = new User();

        $uid = $user->add(['name' => 'id_by_name']);
        $this->assertGreaterThan(0, $uid);
        $this->assertSame($uid, $user->getIdByName('id_by_name'));
    }

    public function testGetIdByField()
    {
        $user = new User();

        $uid = $user->add([
            'name'   => 'id_by_field',
            'phone'  => '+33123456789',
        ]);
        $this->assertGreaterThan(0, $uid);
        $this->assertSame($uid, $user->getIdByField('phone', '+33123456789'));

        $this->assertGreaterThan(
            0,
            $user->add([
                'name'   => 'id_by_field2',
                'phone'  => '+33123456789',
            ])
        );
        $this->assertFalse($user->getIdByField('phone', '+33123456789'));
        $this->assertFalse($user->getIdByField('phone', 'donotexists'));
    }

    public function testgetAdditionalMenuOptions()
    {
        $this->login();

        $user = new User();
        $this->assertCount(1, $user->getAdditionalMenuOptions());
        $this->assertArrayHasKey('ldap', $user->getAdditionalMenuOptions());

        $this->login('normal', 'normal');
        $user = new User();
        $this->assertFalse($user->getAdditionalMenuOptions());
    }

    protected function passwordExpirationMethodsProvider()
    {
        $time = time();

        return [
            [
                'creation_date'                   => $_SESSION['glpi_currenttime'],
                'last_update'                     => date('Y-m-d H:i:s', strtotime('-10 years', $time)),
                'expiration_delay'                => -1,
                'expiration_notice'               => -1,
                'expected_expiration_time'        => null,
                'expected_should_change_password' => false,
                'expected_has_password_expire'    => false,
            ],
            [
                'creation_date'                   => $_SESSION['glpi_currenttime'],
                'last_update'                     => date('Y-m-d H:i:s', strtotime('-10 days', $time)),
                'expiration_delay'                => 15,
                'expiration_notice'               => -1,
                'expected_expiration_time'        => strtotime('+5 days', $time),
                'expected_should_change_password' => false, // not yet in notice time
                'expected_has_password_expire'    => false,
            ],
            [
                'creation_date'                   => $_SESSION['glpi_currenttime'],
                'last_update'                     => date('Y-m-d H:i:s', strtotime('-10 days', $time)),
                'expiration_delay'                => 15,
                'expiration_notice'               => 10,
                'expected_expiration_time'        => strtotime('+5 days', $time),
                'expected_should_change_password' => true,
                'expected_has_password_expire'    => false,
            ],
            [
                'creation_date'                   => $_SESSION['glpi_currenttime'],
                'last_update'                     => date('Y-m-d H:i:s', strtotime('-20 days', $time)),
                'expiration_delay'                => 15,
                'expiration_notice'               => -1,
                'expected_expiration_time'        => strtotime('-5 days', $time),
                'expected_should_change_password' => true,
                'expected_has_password_expire'    => true,
            ],
            [
                'creation_date'                   => $_SESSION['glpi_currenttime'],
                'last_update'                     => null,
                'expiration_delay'                => 15,
                'expiration_notice'               => -1,
                'expected_expiration_time'        => strtotime('+15 days', strtotime($_SESSION['glpi_currenttime'])),
                'expected_should_change_password' => false,
                'expected_has_password_expire'    => false,
            ],
            [
                'creation_date'                   => '2021-12-03 17:54:32',
                'last_update'                     => null,
                'expiration_delay'                => 15,
                'expiration_notice'               => -1,
                'expected_expiration_time'        => strtotime('2021-12-18 17:54:32'),
                'expected_should_change_password' => true,
                'expected_has_password_expire'    => true,
            ],
        ];
    }

    public function testPasswordExpirationMethods()
    {
        global $CFG_GLPI;

        $data = $this->passwordExpirationMethodsProvider();
        foreach ($data as $row) {
            $creation_date = $row['creation_date'];
            $last_update = $row['last_update'];
            $expiration_delay = $row['expiration_delay'];
            $expiration_notice = $row['expiration_notice'];
            $expected_expiration_time = $row['expected_expiration_time'];
            $expected_should_change_password = $row['expected_should_change_password'];
            $expected_has_password_expire = $row['expected_has_password_expire'];

            $user = new User();
            $username = 'prepare_for_update_' . mt_rand();
            $user_id = $user->add(
                [
                    'date_creation' => $creation_date,
                    'name' => $username,
                    'password' => 'pass',
                    'password2' => 'pass',
                ]
            );
            $this->assertGreaterThan(0, $user_id);
            $this->assertTrue($user->update(['id' => $user_id, 'password_last_update' => $last_update]));
            $this->assertTrue($user->getFromDB($user->fields['id']));

            $cfg_backup = $CFG_GLPI;
            $CFG_GLPI['password_expiration_delay'] = $expiration_delay;
            $CFG_GLPI['password_expiration_notice'] = $expiration_notice;

            $expiration_time = $user->getPasswordExpirationTime();
            $should_change_password = $user->shouldChangePassword();
            $has_password_expire = $user->hasPasswordExpired();

            $CFG_GLPI = $cfg_backup;

            $this->assertEquals($expected_expiration_time, $expiration_time);
            $this->assertEquals($expected_should_change_password, $should_change_password);
            $this->assertEquals($expected_has_password_expire, $has_password_expire);
        }
    }


    public static function cronPasswordExpirationNotificationsProvider()
    {
        return [
            // validate that cron does nothing if password expiration is not active (default config)
            [
                'expiration_delay'               => -1,
                'notice_delay'                   => -1,
                'lock_delay'                     => -1,
                'cron_limit'                     => 100,
                'expected_result'                => 0, // 0 = nothing to do
                'expected_notifications_count'   => 0,
                'expected_lock_count'            => 0,
            ],
            // validate that cron send no notification if password_expiration_notice == -1
            [
                'expiration_delay'               => 15,
                'notice_delay'                   => -1,
                'lock_delay'                     => -1,
                'cron_limit'                     => 100,
                'expected_result'                => 0, // 0 = nothing to do
                'expected_notifications_count'   => 0,
                'expected_lock_count'            => 0,
            ],
            // validate that cron send notifications instantly if password_expiration_notice == 0
            [
                'expiration_delay'               => 50,
                'notice_delay'                   => 0,
                'lock_delay'                     => -1,
                'cron_limit'                     => 100,
                'expected_result'                => 1, // 1 = fully processed
                'expected_notifications_count'   => 5, // 5 users should be notified (them which has password set more than 50 days ago)
                'expected_lock_count'            => 0,
            ],
            // validate that cron send notifications before expiration if password_expiration_notice > 0
            [
                'expiration_delay'               => 50,
                'notice_delay'                   => 20,
                'lock_delay'                     => -1,
                'cron_limit'                     => 100,
                'expected_result'                => 1, // 1 = fully processed
                'expected_notifications_count'   => 7, // 7 users should be notified (them which has password set more than 50-20 days ago)
                'expected_lock_count'            => 0,
            ],
            // validate that cron returns partial result if there is too many notifications to send
            [
                'expiration_delay'               => 50,
                'notice_delay'                   => 20,
                'lock_delay'                     => -1,
                'cron_limit'                     => 5,
                'expected_result'                => -1, // -1 = partially processed
                'expected_notifications_count'   => 5, // 5 on 7 users should be notified (them which has password set more than 50-20 days ago)
                'expected_lock_count'            => 0,
            ],
            // validate that cron disable users instantly if password_expiration_lock_delay == 0
            [
                'expiration_delay'               => 50,
                'notice_delay'                   => -1,
                'lock_delay'                     => 0,
                'cron_limit'                     => 100,
                'expected_result'                => 1, // 1 = fully processed
                'expected_notifications_count'   => 0,
                'expected_lock_count'            => 5, // 5 users should be locked (them which has password set more than 50 days ago)
            ],
            // validate that cron disable users with given delay if password_expiration_lock_delay > 0
            [
                'expiration_delay'               => 20,
                'notice_delay'                   => -1,
                'lock_delay'                     => 10,
                'cron_limit'                     => 100,
                'expected_result'                => 1, // 1 = fully processed
                'expected_notifications_count'   => 0,
                'expected_lock_count'            => 7, // 7 users should be locked (them which has password set more than 20+10 days ago)
            ],
        ];
    }

    #[DataProvider('cronPasswordExpirationNotificationsProvider')]
    public function testCronPasswordExpirationNotifications(
        int $expiration_delay,
        int $notice_delay,
        int $lock_delay,
        int $cron_limit,
        int $expected_result,
        int $expected_notifications_count,
        int $expected_lock_count
    ) {
        global $CFG_GLPI, $DB;

        $this->login();

        // create 10 users with different password_last_update dates
        // first has its password set 1 day ago
        // second has its password set 11 day ago
        // and so on
        // tenth has its password set 91 day ago
        $user = new User();
        for ($i = 1; $i < 100; $i += 10) {
            $user_id = $user->add(
                [
                    'name'     => 'cron_user_' . mt_rand(),
                    'authtype' => \Auth::DB_GLPI,
                ]
            );
            $this->assertGreaterThan(0, $user_id);
            //FIXME: why add then immeditaly update? Should not last_update set directly in add?
            $this->assertTrue(
                $user->update(
                    [
                        'id' => $user_id,
                        'password_last_update' => date('Y-m-d H:i:s', strtotime('-' . $i . ' days')),
                    ]
                )
            );
        }

        $crontask = new \CronTask();
        $this->assertTrue($crontask->getFromDBbyName(User::getType(), 'passwordexpiration'));
        $crontask->fields['param'] = $cron_limit;

        $cfg_backup = $CFG_GLPI;
        $CFG_GLPI['password_expiration_delay'] = $expiration_delay;
        $CFG_GLPI['password_expiration_notice'] = $notice_delay;
        $CFG_GLPI['password_expiration_lock_delay'] = $lock_delay;
        $CFG_GLPI['use_notifications']  = true;
        $CFG_GLPI['notifications_ajax'] = 1;
        $result = User::cronPasswordExpiration($crontask);
        $CFG_GLPI = $cfg_backup;

        $this->assertEquals($expected_result, $result);
        $this->assertEquals(
            $expected_notifications_count,
            countElementsInTable(\Alert::getTable(), ['itemtype' => User::getType()])
        );
        $DB->delete(\Alert::getTable(), ['itemtype' => User::getType()]); // reset alerts

        $user_crit = [
            'authtype'  => \Auth::DB_GLPI,
            'is_active' => 0,
        ];
        $this->assertEquals($expected_lock_count, countElementsInTable(User::getTable(), $user_crit));
        $DB->update(User::getTable(), ['is_active' => 1], $user_crit); // reset users
    }

    protected function providerGetSubstitutes()
    {
        // remove all substitutes, if any
        $validator_substitute = new \ValidatorSubstitute();
        $testedClass = User::class;
        $validator_substitute->deleteByCriteria([
            'users_id' => $testedClass::getIdByName('normal'),
        ]);
        yield [
            'input' => $testedClass::getIdByName('normal'),
            'expected' => [],
        ];

        $this->login('normal', 'normal');
        $validator_substitute->updateSubstitutes([
            'users_id' => $testedClass::getIdByName('normal'),
            'substitutes' => [$testedClass::getIdByName('glpi')],
        ]);
        yield [
            'input' => $testedClass::getIdByName('normal'),
            'expected' => [$testedClass::getIdByName('glpi')],
        ];

        $validator_substitute->updateSubstitutes([
            'users_id' => $testedClass::getIdByName('normal'),
            'substitutes' => [$testedClass::getIdByName('glpi'), 3],
        ]);
        yield [
            'input' => $testedClass::getIdByName('normal'),
            'expected' => [$testedClass::getIdByName('glpi'), 3],
        ];
    }


    public function testGetSubstitutes(): void
    {
        $data = $this->providerGetSubstitutes();
        foreach ($data as $row) {
            $input = $row['input'];
            $expected = $row['expected'];

            $instance = new User();
            $instance->getFromDB($input);
            $output = $instance->getSubstitutes();
            $this->assertEquals($expected, $output);
        }
    }

    protected function providerGetDelegators()
    {
        // remove all delegators, if any
        $validator_substitute = new \ValidatorSubstitute();
        $testedClass = User::class;
        $validator_substitute->deleteByCriteria([
            'users_id_substitute' => $testedClass::getIdByName('normal'),
        ]);
        yield [
            'input' => $testedClass::getIdByName('normal'),
            'expected' => [],
        ];

        $this->login('glpi', 'glpi');
        $validator_substitute->updateSubstitutes([
            'users_id' => $testedClass::getIdByName('glpi'),
            'substitutes' => [$testedClass::getIdByName('normal')],
        ]);
        yield [
            'input' => $testedClass::getIdByName('normal'),
            'expected' => [$testedClass::getIdByName('glpi')],
        ];

        $this->login('post-only', 'postonly');
        $validator_substitute->updateSubstitutes([
            'users_id' => $testedClass::getIdByName('post-only'),
            'substitutes' => [$testedClass::getIdByName('normal')],
        ]);
        yield [
            'input' => $testedClass::getIdByName('normal'),
            'expected' => [$testedClass::getIdByName('glpi'), $testedClass::getIdByName('post-only')],
        ];
    }

    public function testGetDelegators(): void
    {
        $data = $this->providerGetDelegators();
        foreach ($data as $row) {
            $input = $row['input'];
            $expected = $row['expected'];

            $instance = new User();
            $instance->getFromDB($input);
            $output = $instance->getDelegators($input);
            $this->assertEquals($expected, $output);
        }
    }

    protected function providerIsSubstituteOf()
    {
        $validator_substitute = new \ValidatorSubstitute();
        $testedClass = User::class;
        $validator_substitute->deleteByCriteria([
            'users_id' => $testedClass::getIdByName('normal'),
        ]);
        yield [
            'users_id'           => $testedClass::getIdByName('glpi'),
            'users_id_delegator' => $testedClass::getIdByName('normal'),
            'use_date_range'     => false,
            'expected'           => false,
        ];

        $validator_substitute->add([
            'users_id' => $testedClass::getIdByName('normal'),
            'users_id_substitute' => $testedClass::getIdByName('glpi'),
        ]);
        yield [
            'users_id'           => $testedClass::getIdByName('glpi'),
            'users_id_delegator' => $testedClass::getIdByName('normal'),
            'use_date_range'     => false,
            'expected'           => true,
        ];

        $instance = new User();
        $success = $instance->update([
            'id' => $testedClass::getIdByName('normal'),
            'substitution_end_date' => '1999-01-01 12:00:00',
        ]);
        $this->assertTrue($success);
        yield [
            'users_id'           => $testedClass::getIdByName('glpi'),
            'users_id_delegator' => $testedClass::getIdByName('normal'),
            'use_date_range'     => true,
            'expected'           => false,
        ];

        $success = $instance->update([
            'id' => $testedClass::getIdByName('normal'),
            'substitution_end_date' => '',
            'substitution_start_date' => (new DateTime())->add(new DateInterval('P1Y'))->format('Y-m-d H:i:s'),
        ]);
        $this->assertTrue($success);
        yield [
            'users_id'           => $testedClass::getIdByName('glpi'),
            'users_id_delegator' => $testedClass::getIdByName('normal'),
            'use_date_range'     => true,
            'expected'           => false,
        ];

        $success = $instance->update([
            'id' => $testedClass::getIdByName('normal'),
            'substitution_end_date' => (new DateTime())->add(new DateInterval('P2Y'))->format('Y-m-d H:i:s'),
            'substitution_start_date' => (new DateTime())->add(new DateInterval('P1Y'))->format('Y-m-d H:i:s'),
        ]);
        $this->assertTrue($success);
        yield [
            'users_id'           => $testedClass::getIdByName('glpi'),
            'users_id_delegator' => $testedClass::getIdByName('normal'),
            'use_date_range'     => true,
            'expected'           => false,
        ];

        $success = $instance->update([
            'id' => $testedClass::getIdByName('normal'),
            'substitution_end_date' => (new DateTime())->sub(new DateInterval('P1Y'))->format('Y-m-d H:i:s'),
            'substitution_start_date' => (new DateTime())->sub(new DateInterval('P2Y'))->format('Y-m-d H:i:s'),
        ]);
        $this->assertTrue($success);
        yield [
            'users_id'           => $testedClass::getIdByName('glpi'),
            'users_id_delegator' => $testedClass::getIdByName('normal'),
            'use_date_range'     => true,
            'expected'           => false,
        ];

        $success = $instance->update([
            'id' => $testedClass::getIdByName('normal'),
            'substitution_end_date' => (new DateTime())->add(new DateInterval('P1M'))->format('Y-m-d H:i:s'),
            'substitution_start_date' => (new DateTime())->sub(new DateInterval('P1M'))->format('Y-m-d H:i:s'),
        ]);
        $this->assertTrue($success);
        yield [
            'users_id'           => $testedClass::getIdByName('glpi'),
            'users_id_delegator' => $testedClass::getIdByName('normal'),
            'use_date_range'     => true,
            'expected'           => true,
        ];

        $success = $instance->update([
            'id' => $testedClass::getIdByName('normal'),
            'substitution_start_date' => (new DateTime())->sub(new DateInterval('P1M'))->format('Y-m-d H:i:s'),
        ]);
        $this->assertTrue($success);
        yield [
            'users_id'           => $testedClass::getIdByName('glpi'),
            'users_id_delegator' => $testedClass::getIdByName('normal'),
            'use_date_range'     => true,
            'expected'           => true,
        ];

        $success = $instance->update([
            'id' => $testedClass::getIdByName('normal'),
            'substitution_end_date' => (new DateTime())->add(new DateInterval('P1M'))->format('Y-m-d H:i:s'),
        ]);
        $this->assertTrue($success);
        yield [
            'users_id'           => $testedClass::getIdByName('glpi'),
            'users_id_delegator' => $testedClass::getIdByName('normal'),
            'use_date_range'     => true,
            'expected'           => true,
        ];
    }

    public function testIsSubstituteOf(): void
    {
        $data = $this->providerIsSubstituteOf();
        foreach ($data as $row) {
            $users_id = $row['users_id'];
            $users_id_delegator = $row['users_id_delegator'];
            $use_date_range = $row['use_date_range'];
            $expected = $row['expected'];

            $instance = new User();
            $instance->getFromDB($users_id);
            $output = $instance->isSubstituteOf($users_id_delegator, $use_date_range);
            $this->assertEquals($expected, $output);
        }
    }

    public function testGetUserByForgottenPasswordToken()
    {
        global $DB, $CFG_GLPI;

        // Set the password_forget_token of TU_USER to some random hex string and set the password_forget_token_date to now - 5 days
        $token = bin2hex(random_bytes(16));
        $this->assertTrue(
            $DB->update(
                'glpi_users',
                [
                    'password_forget_token' => (new \GLPIKey())->encrypt($token),
                    'password_forget_token_date' => date('Y-m-d H:i:s', strtotime('-5 days')),
                ],
                [
                    'id' => getItemByTypeName('User', TU_USER, true),
                ]
            )
        );

        // Set password_init_token_delay config option to 1 day
        $CFG_GLPI['password_init_token_delay'] = DAY_TIMESTAMP;

        $this->assertNull(User::getUserByForgottenPasswordToken($token));

        // Set password_init_token_delay config option to 10 days
        $CFG_GLPI['password_init_token_delay'] = DAY_TIMESTAMP * 10;

        $this->assertNotNull(User::getUserByForgottenPasswordToken($token));
    }

    /**
     * Data provider for testValidatePassword
     *
     * @return iterable
     */
    protected function testValidatePasswordProvider(): iterable
    {
        global $CFG_GLPI;

        // Load test subject
        $user = getItemByTypeName('User', TU_USER);

        // Password security must be disabled by default
        $this->assertFalse((bool) $CFG_GLPI['use_password_security']);
        yield [$user, 'mypass'];

        // Enable security
        $CFG_GLPI['use_password_security'] = 1;
        $this->assertEquals(8, (int) $CFG_GLPI['password_min_length']);
        $this->assertEquals(1, (int) $CFG_GLPI['password_need_number']);
        $this->assertEquals(1, (int) $CFG_GLPI['password_need_letter']);
        $this->assertEquals(1, (int) $CFG_GLPI['password_need_caps']);
        $this->assertEquals(1, (int) $CFG_GLPI['password_need_symbol']);
        $errors = [
            'Password too short!',
            'Password must include at least a digit!',
            'Password must include at least a lowercase letter!',
            'Password must include at least a uppercase letter!',
            'Password must include at least a symbol!',
        ];
        yield [$user, '', $errors];

        // Increase password length
        $errors = [
            'Password must include at least a digit!',
            'Password must include at least a uppercase letter!',
            'Password must include at least a symbol!',
        ];
        yield [$user, 'mypassword', $errors];

        // Reduce minimum length
        $CFG_GLPI['password_min_length'] = strlen('mypass');
        $errors = [
            'Password must include at least a digit!',
            'Password must include at least a uppercase letter!',
            'Password must include at least a symbol!',
        ];
        yield [$user, 'mypass', $errors];
        $CFG_GLPI['password_min_length'] = 8; //reset

        // Add digit to password
        $errors = [
            'Password must include at least a uppercase letter!',
            'Password must include at least a symbol!',
        ];
        yield [$user, 'my1password', $errors];

        // Disable digit validation
        $CFG_GLPI['password_need_number'] = 0;
        $errors = [
            'Password must include at least a uppercase letter!',
            'Password must include at least a symbol!',
        ];
        yield [$user, 'mypassword', $errors];
        $CFG_GLPI['password_need_number'] = 1; //reset

        // Add uppercase letter to password
        yield [$user, 'my1paSsword', ['Password must include at least a symbol!']];

        // Disable uppercase validation
        $CFG_GLPI['password_need_caps'] = 0;
        yield [$user, 'my1password', ['Password must include at least a symbol!']];
        $CFG_GLPI['password_need_caps'] = 1; //reset

        // Add symbol to password
        yield [$user, 'my1paSsw@rd'];

        // Disable password validation
        $CFG_GLPI['password_need_symbol'] = 0;
        yield [$user, 'my1paSsword'];
        $CFG_GLPI['password_need_symbol'] = 1; //reset

        // Test password history setting
        $this->login();
        $CFG_GLPI['use_password_security'] = 0; // Disable others checks
        $CFG_GLPI['non_reusable_passwords_count'] = 3; // Check last 3 password (current + previous 2)
        $password1 = TU_PASS; // Current password
        $password2 = "P@ssword2"; // First password change
        $password3 = "P@ssword3"; // Second password change
        $password4 = "P@ssword4"; // Not yet used password
        $this->updateItem('User', $user->getID(), ['current_password' => $password1, 'password' => $password2, 'password2' => $password2], ['current_password', 'password', 'password2']);
        $this->updateItem('User', $user->getID(), ['current_password' => $password2, 'password' => $password3, 'password2' => $password3], ['current_password', 'password', 'password2']);
        $this->assertTrue($user->getFromDB($user->fields['id']));

        // Last 3 passwords should not work
        yield [$user, $password1, ["Password was used too recently."]];
        yield [$user, $password2, ["Password was used too recently."]];
        yield [$user, $password3, ["Password was used too recently."]];

        // Never used before password, should work
        yield [$user, $password4];
    }

    /**
     * Tests for $user->validatePassword()
     *
     * @param User  $user     Test subject
     * @param string $password Password to validate
     * @param array  $errors   Expected errors
     *
     * @return void
     */
    public function testValidatePassword(): void
    {
        $data = $this->testValidatePasswordProvider();
        foreach ($data as $row) {
            $user = $row[0];
            $password = $row[1];
            $errors = $row[2] ?? [];

            $expected = count($errors) === 0;
            $password_errors = [];
            $this->assertEquals($expected, $user->validatePassword($password, $password_errors));
            $this->assertEquals($errors, $password_errors);
        }
    }

    /**
     * Tests if the last super admin user can be deleted or disabled
     *
     * @return void
     */
    public function testLastAdministratorDeleteOrDisable(): void
    {
        // Default: only one super admin account
        $super_admin = getItemByTypeName('Profile', 'Super-Admin');
        $this->assertTrue($super_admin->isLastSuperAdminProfile());

        // Default: 3 users with super admin account authorizations
        $users = (new User())->find([
            'id' => new QuerySubQuery([
                'SELECT' => 'users_id',
                'FROM'   => Profile_User::getTable(),
                'WHERE'  => [
                    'profiles_id' => $super_admin->fields['id'],
                ],
            ]),
        ]);
        $this->assertCount(3, $users);
        $this->assertEquals(
            ['glpi', TU_USER, "jsmith123"],
            array_column($users, 'name')
        );

        $glpi = getItemByTypeName('User', 'glpi');
        $tu_user = getItemByTypeName('User', TU_USER);
        $jsmith123 = getItemByTypeName('User', 'jsmith123');

        // Delete other users
        $this->login('glpi', 'glpi');
        $this->assertTrue($tu_user->canDeleteItem());
        $this->assertTrue($tu_user->delete(['id' => $tu_user->getID()]));
        $this->assertTrue($jsmith123->canDeleteItem());
        $this->assertTrue($jsmith123->delete(['id' => $jsmith123->getID()]));

        // Last user, can't be deleted or disabled
        $this->assertTrue($glpi->update([
            'id'        => $glpi->getID(),
            'is_active' => false,
        ]));
        $this->hasSessionMessages(ERROR, [
            "Can&#039;t set user as inactive as it is the only remaining super administrator.",
        ]);
        $glpi->getFromDB($glpi->getId());
        $this->assertEquals(true, (bool) $glpi->fields['is_active']);
        $this->assertFalse($glpi->canDeleteItem());

        // Can still be deleted by calling delete directly, maybe it should not be possible ?
        $this->assertTrue($glpi->delete(['id' => $glpi->getID()]));
    }

    public function testCannotDeleteUserWithMoreRights(): void
    {
        // Technician profile has DELETE and PURGE rights on users
        $this->login('tech', 'tech');

        // Super-Admin user: more rights than the current user
        $jsmith123 = getItemByTypeName('User', 'jsmith123');
        $this->assertFalse($jsmith123->canDeleteItem());
        $this->assertFalse($jsmith123->canPurgeItem());
        $this->assertFalse($jsmith123->can($jsmith123->getID(), DELETE));
        $this->assertFalse($jsmith123->can($jsmith123->getID(), PURGE));

        // Self-Service user: less rights than the current user
        $post_only = getItemByTypeName('User', 'post-only');
        $this->assertTrue($post_only->canDeleteItem());
        $this->assertTrue($post_only->canPurgeItem());
    }

    public function testUserPreferences()
    {
        if (version_compare(PHP_VERSION, '8.0', '<')) {
            // Cannot use `@php 8.0` to skip test as we want to ensure that test suite fails if methods are skipped
            // (to detect missing extensions for instance).
            $this->assertTrue(true);
            return;
        }

        $user = new User();
        $users_id = $user->add([
            'name' => 'for preferences',
            'login' => 'for preferences',
            'password' => 'for preferences',
            'password2' => 'for preferences',
            'profiles_id' => 4,
        ]);
        $this->assertGreaterThan(0, $users_id);

        $this->login('for preferences', 'for preferences');
        $this->assertTrue($user->getFromDB($users_id));
        $this->assertNull($user->fields['show_count_on_tabs']);
        $this->assertEquals(1, $_SESSION['glpishow_count_on_tabs']);

        $itil_layout_1 = '{"collapsed":"true","expanded":"false","items":{"item-main":"false","actors":"false","items":"false","service-levels":"false","linked_tickets":"false"}}';
        $this->assertTrue(
            $user->update([
                'id' => $users_id,
                'show_count_on_tabs' => '0',
                'itil_layout' => $itil_layout_1,
            ])
        );

        // pref should be updated even without logout/login
        $this->assertEquals(0, $_SESSION['glpishow_count_on_tabs']);
        $this->assertEquals($itil_layout_1, $_SESSION['glpiitil_layout']);

        // logout/login and check prefs
        $this->logOut();
        $this->login('for preferences', 'for preferences');
        $this->assertEquals(0, $_SESSION['glpishow_count_on_tabs']);
        $this->assertEquals($itil_layout_1, $_SESSION['glpiitil_layout']);


        $this->assertTrue($user->getFromDB($users_id));
        $this->assertEquals(0, $user->fields['show_count_on_tabs']);
        $this->assertEquals($itil_layout_1, $user->fields['itil_layout']);

        $itil_layout_2 = '{"collapsed":"false","expanded":"true"}';
        $this->assertTrue(
            $user->update([
                'id' => $users_id,
                'show_count_on_tabs' => '1',
                'itil_layout' => $itil_layout_2,
            ])
        );

        // pref should be updated even without logout/login
        $this->assertEquals(1, $_SESSION['glpishow_count_on_tabs']);
        $this->assertEquals($itil_layout_2, $_SESSION['glpiitil_layout']);

        // logout/login and check prefs
        $this->logOut();
        $this->login('for preferences', 'for preferences');
        $this->assertEquals(1, $_SESSION['glpishow_count_on_tabs']);
        $this->assertEquals($itil_layout_2, $_SESSION['glpiitil_layout']);

        $this->assertTrue($user->getFromDB($users_id));
        $this->assertNull($user->fields['show_count_on_tabs']);
        $this->assertEquals($itil_layout_2, $user->fields['itil_layout']);
    }

    /**
     * Test that user_dn_hash is correctly set on user creation and update
     *
     * @return void
     */
    public function testUserDnIsHashedOnAddAndUpdate(): void
    {
        // Create user without dn and check that user_dn_hash is not set
        $user = $this->createItem('User', [
            'name'      => __FUNCTION__,
        ]);
        $this->assertNull($user->fields['user_dn']);
        $this->assertNull($user->fields['user_dn_hash']);

        // Create user with dn and check that user_dn_hash is set
        $dn = 'user=' . __FUNCTION__ . '_created,dc=R&D,dc=glpi-project,dc=org';
        $user = $this->createItem('User', [
            'name'      => __FUNCTION__ . '_created',
            'user_dn'   => $dn,
        ]);
        $this->assertEquals(md5($dn), $user->fields['user_dn_hash']);

        // Update user dn and check that user_dn_hash is updated
        $dn = 'user=' . __FUNCTION__ . '_updated,dc=R&D,dc=glpi-project,dc=org';
        $this->updateItem('User', $user->getID(), [
            'user_dn'   => $dn,
        ]);
        $user->getFromDB($user->getID());
        $this->assertEquals(md5($dn), $user->fields['user_dn_hash']);

        // Set user_dn to empty and check that user_dn_hash is set to null
        $this->updateItem('User', $user->getID(), [
            'user_dn'   => '',
        ]);
        $user->getFromDB($user->getID());
        $this->assertNull($user->fields['user_dn_hash']);

        // Set user_dn to null and check that user_dn_hash is set to null
        $this->updateItem('User', $user->getID(), [
            'user_dn'   => null,
        ]);
        $user->getFromDB($user->getID());
        $this->assertNull($user->fields['user_dn_hash']);
    }

    /**
     * Test that user_dn_hash is correctly used in getFromDBbyDn method
     *
     * @return void
     */
    public function testUserDnHashIsUsedInGetFromDBbyDn(): void
    {
        global $DB;

        $retrievedUser = new User();

        // Get a user with a bad dn
        $this->assertFalse($retrievedUser->getFromDBbyDn(__FUNCTION__));
        $this->assertTrue($retrievedUser->isNewItem());

        // Create a user with a dn
        $dn = 'user=' . __FUNCTION__ . ',dc=R&D,dc=glpi-project,dc=org';
        $user = $this->createItem('User', [
            'name'      => __FUNCTION__,
            'user_dn'   => $dn,
        ]);

        // Retrieve the user using getFromDBbyDn method
        $this->assertTrue($retrievedUser->getFromDBbyDn($dn));
        $this->assertFalse($retrievedUser->isNewItem());

        // Unset user_dn to check that user_dn_hash is used
        $DB->update(
            User::getTable(),
            ['user_dn' => ''],
            ['id' => $user->getID()]
        );

        // Retrieve the user using getFromDBbyDn and check if user_dn_hash is used
        $this->assertTrue($retrievedUser->getFromDBbyDn($dn));
        $this->assertFalse($retrievedUser->isNewItem());
        $this->assertEmpty($retrievedUser->fields['user_dn']);
    }

    public static function getFromDBbyDnWithDuplicateDnProvider(): iterable
    {
        yield 'getFromDBbyDn' => ['with_auth' => false];
        yield 'getFromDBbyDnAndAuth' => ['with_auth' => true];
    }

    #[DataProvider('getFromDBbyDnWithDuplicateDnProvider')]
    public function testGetFromDBbyDnWithDuplicateDn(bool $with_auth): void
    {
        global $DB;

        $dn = 'cn=' . __FUNCTION__ . ',dc=glpi-project,dc=org';
        $auths_id = $this->createItem(AuthLDAP::class, ['name' => __FUNCTION__])->getID();

        // Two accounts sharing the same DN, e.g. a user renamed in the directory
        $old_user = $this->createItem(User::class, ['name' => __FUNCTION__ . '_old']);
        $new_user = $this->createItem(User::class, ['name' => __FUNCTION__ . '_new']);
        $DB->update(
            User::getTable(),
            [
                'authtype'     => \Auth::LDAP,
                'auths_id'     => $auths_id,
                'user_dn'      => $dn,
                'user_dn_hash' => md5($dn),
            ],
            ['id' => [$old_user->getID(), $new_user->getID()]]
        );

        $find = static function (User $user) use ($with_auth, $dn, $auths_id): bool {
            return $with_auth ? $user->getFromDBbyDnAndAuth($dn, $auths_id) : $user->getFromDBbyDn($dn);
        };

        // The inactive account is ignored
        $DB->update(User::getTable(), ['is_active' => 0], ['id' => $old_user->getID()]);
        $user = new User();
        $this->assertTrue($find($user));
        $this->assertSame($new_user->getID(), $user->getID());

        // The account in the trash is ignored
        $DB->update(User::getTable(), ['is_active' => 1, 'is_deleted' => 1], ['id' => $old_user->getID()]);
        $user = new User();
        $this->assertTrue($find($user));
        $this->assertSame($new_user->getID(), $user->getID());

        // Several active accounts: no account is identified, so that the login cannot create another one
        $DB->update(User::getTable(), ['is_deleted' => 0], ['id' => $old_user->getID()]);
        $exception = null;
        try {
            $find(new User());
        } catch (TooManyResultsException $exception) {
        }
        $this->assertInstanceOf(TooManyResultsException::class, $exception);

        // No active account: same, inactive accounts must not lead to a new one
        $DB->update(User::getTable(), ['is_active' => 0], ['id' => [$old_user->getID(), $new_user->getID()]]);
        $this->expectException(TooManyResultsException::class);
        $find(new User());
    }

    public static function toggleSavedSearchPinProvider(): iterable
    {
        foreach (['', '[]', '{}'] as $initial_db_value) {
            // initial empty data
            yield [
                'initial_db_value' => $initial_db_value,
                'itemtype'         => 'Computer',
                'success'          => true,
                'result_db_value'  => '{"Computer":1}',
            ];
        }

        // toggle to 1
        yield [
            'initial_db_value' => '{"Computer":0,"Monitor":1}',
            'itemtype'         => 'Computer',
            'success'          => true,
            'result_db_value'  => '{"Computer":1,"Monitor":1}',
        ];

        // toggle to 0
        yield [
            'initial_db_value' => '{"Computer":1,"Monitor":1}',
            'itemtype'         => 'Monitor',
            'success'          => true,
            'result_db_value'  => '{"Computer":1,"Monitor":0}',
        ];

        // namespaced itemtype
        yield [
            'initial_db_value' => '{"Computer":1,"Monitor":0}',
            'itemtype'         => 'Glpi\\Socket',
            'success'          => true,
            'result_db_value'  => '{"Computer":1,"Monitor":0,"Glpi\\\\Socket":1}',
        ];

        // invalid itemtype
        yield [
            'initial_db_value' => '{"Computer":1,"Monitor":1}',
            'itemtype'         => 'This is not a valid itemtype',
            'success'          => false,
            'result_db_value'  => '{"Computer":1,"Monitor":1}',
        ];
    }

    #[DataProvider('toggleSavedSearchPinProvider')]
    public function testToggleSavedSearchPin(string $initial_db_value, string $itemtype, bool $success, string $result_db_value): void
    {
        $user = $this->createItem(
            User::class,
            [
                'name'                  => __FUNCTION__ . (string) mt_rand(),
                'savedsearches_pinned'  => $initial_db_value,
            ]
        );

        $this->assertEquals($success, $user->toggleSavedSearchPin($itemtype));
        $this->assertTrue($user->getFromDb($user->getID()));
        $this->assertEquals($result_db_value, $user->fields['savedsearches_pinned']);

        // result value in DB is always a valid JSON string
        $this->assertEquals(
            json_decode($result_db_value, true),
            importArrayFromDB($user->fields['savedsearches_pinned'])
        );
    }

    public function testUnsetUndisclosedFields()
    {
        $users_passwords = [
            TU_USER     => TU_PASS,
            'glpi'      => 'glpi',
            'tech'      => 'tech',
            'normal'    => 'normal',
            'post-only' => 'postonly',
        ];

        $users_matrix = [
            TU_USER => [
                TU_USER     => true,
                'glpi'      => true,
                'tech'      => true,
                'normal'    => true,
                'post-only' => true,
            ],
            'glpi' => [
                TU_USER     => true,
                'glpi'      => true,
                'tech'      => true,
                'normal'    => true,
                'post-only' => true,
            ],
            'tech' => [
                TU_USER     => false,
                'glpi'      => false,
                'tech'      => true,
                'normal'    => false, // has some more rights somewhere
                'post-only' => true,
            ],
            'normal' => [
                TU_USER     => false,
                'glpi'      => false,
                'tech'      => false,
                'normal'    => true,
                'post-only' => false, // no update right
            ],
            'post-only' => [
                TU_USER     => false,
                'glpi'      => false,
                'tech'      => false,
                'normal'    => false,
                'post-only' => true,
            ],
        ];

        foreach ($users_matrix as $login => $targer_users_names) {
            $this->login($login, $users_passwords[$login]);

            foreach ($targer_users_names as $target_user_name => $disclose) {
                $target_user = \getItemByTypeName(User::class, $target_user_name);

                $fields = $target_user->fields;
                $this->assertArrayHasKey('password', $fields);
                $this->assertArrayHasKey('personal_token', $fields);
                $this->assertArrayHasKey('api_token', $fields);
                $this->assertArrayHasKey('cookie_token', $fields);
                $this->assertArrayHasKey('password_forget_token', $fields);
                $this->assertArrayHasKey('password_forget_token_date', $fields);

                User::unsetUndisclosedFields($fields);

                $this->assertEquals(false, \array_key_exists('password', $fields));
                $this->assertEquals(false, \array_key_exists('personal_token', $fields));
                $this->assertEquals(false, \array_key_exists('api_token', $fields));
                $this->assertEquals(false, \array_key_exists('cookie_token', $fields));
                $this->assertEquals($disclose, \array_key_exists('password_forget_token', $fields));
                $this->assertEquals($disclose, \array_key_exists('password_forget_token_date', $fields));
            }
        }
    }

    public function testUnsetUndisclosedFieldsWithPartialFields()
    {
        $fields = [
            //'id' is missing
            'name'                       => 'test',
            'password'                   => \bin2hex(\random_bytes(16)),
            'api_token'                  => \bin2hex(\random_bytes(16)),
            'cookie_token'               => \bin2hex(\random_bytes(16)),
            'password_forget_token'      => \bin2hex(\random_bytes(16)),
            'personal_token'             => \bin2hex(\random_bytes(16)),
            'password_forget_token_date' => '2024-10-25 13:15:12',
        ];

        User::unsetUndisclosedFields($fields);

        $this->assertEquals(['name' => 'test'], $fields);
    }

    public function testReapplyRightRules()
    {
        $this->login();
        $entities_id = $this->getTestRootEntity(true);

        $user = new User();
        $user->getFromDB($_SESSION['glpiID']);

        // Create a group that will be used to add a profile
        $group = new Group();
        $groups_id = $group->add([
            'name' => __FUNCTION__,
            'entities_id' => $entities_id,
        ]);

        // Create a profile that will be added to the user
        $profile = new \Profile();
        $profiles_id = $profile->add([
            'name' => __FUNCTION__,
        ]);

        // Create a rule that associates the profile to users with the group
        $rule = new \RuleRight();
        $rules_id = $rule->add([
            'name' => __FUNCTION__,
            'entities_id' => $entities_id,
            'match' => 'AND',
        ]);
        (new \RuleCriteria())->add([
            'rules_id' => $rules_id,
            'criteria' => '_groups_id',
            'condition' => 0,
            'pattern' => $groups_id,
        ]);
        $action = new \RuleAction();
        $action->add([
            'rules_id' => $rules_id,
            'action_type' => 'assign',
            'field' => 'profiles_id',
            'value' => $profiles_id,
        ]);
        $action->add([
            'rules_id' => $rules_id,
            'action_type' => 'assign',
            'field' => 'entities_id',
            'value' => $entities_id,
        ]);

        $this->assertNotContains($profiles_id, Profile_User::getUserProfiles($user->getID()));

        $group_user = new Group_User();
        $group_user_id = $group_user->add([
            'groups_id' => $groups_id,
            'users_id' => $user->getID(),
        ]);

        $user->reapplyRightRules();
        $this->assertContains($profiles_id, Profile_User::getUserProfiles($user->getID()));

        $group_user->delete(['id' => $group_user_id]);
        $user->reapplyRightRules();
        $this->assertNotContains($profiles_id, Profile_User::getUserProfiles($user->getID()));
    }

    /**
     * Create a user member of a new group, and an authorization rule matching this group.
     *
     * @param array<string, mixed> $user_input   Additional input of the created user
     * @param array<string, mixed> $rule_actions Rule actions, as `field => value`
     */
    private function createUserMatchingRightRule(string $name, array $user_input, array $rule_actions): User
    {
        $root_entity_id = $this->getTestRootEntity(true);

        $group = $this->createItem(Group::class, [
            'name'        => $name,
            'entities_id' => $root_entity_id,
        ]);
        $user = $this->createItem(User::class, ['name' => $name] + $user_input);
        $this->createItem(Group_User::class, [
            'groups_id' => $group->getID(),
            'users_id'  => $user->getID(),
        ]);

        $rule = $this->createItem(\RuleRight::class, [
            'name'        => $name,
            'entities_id' => $root_entity_id,
            'match'       => 'AND',
            'sub_type'    => \RuleRight::class,
            'is_active'   => 1,
        ]);
        $this->createItem(\RuleCriteria::class, [
            'rules_id'  => $rule->getID(),
            'criteria'  => '_groups_id',
            'condition' => \Rule::PATTERN_IS,
            'pattern'   => $group->getID(),
        ]);
        foreach ($rule_actions as $field => $value) {
            $this->createItem(\RuleAction::class, [
                'rules_id'    => $rule->getID(),
                'action_type' => 'assign',
                'field'       => $field,
                'value'       => $value,
            ]);
        }

        $this->assertTrue($user->getFromDB($user->getID()));

        return $user;
    }

    public function testReapplyRightRulesSetsDefaultProfileAndEntity()
    {
        $this->login();
        $root_entity_id  = $this->getTestRootEntity(true);
        $child_entity_id = getItemByTypeName(\Entity::class, '_test_child_1', true);
        $profile         = $this->createItem(\Profile::class, ['name' => __FUNCTION__]);

        // Rule that assigns the profile on the child entity, and uses them as default profile and entity
        $user = $this->createUserMatchingRightRule(
            __FUNCTION__,
            ['entities_id' => $root_entity_id],
            [
                'profiles_id'          => $profile->getID(),
                'entities_id'          => $child_entity_id,
                '_profiles_id_default' => $profile->getID(),
                '_entities_id_default' => $child_entity_id,
            ]
        );
        $this->assertNotEquals($profile->getID(), $user->fields['profiles_id']);
        $this->assertNotEquals($child_entity_id, $user->fields['entities_id']);

        $this->assertTrue($user->reapplyRightRules());

        $this->assertContains($profile->getID(), Profile_User::getUserProfiles($user->getID()));

        // Default profile and entity set by the rule must be persisted
        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertEquals($profile->getID(), $user->fields['profiles_id']);
        $this->assertEquals($child_entity_id, $user->fields['entities_id']);

        // Nothing left to change: reapplying the rules again is still a success
        $this->assertTrue($user->reapplyRightRules());
        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertEquals($profile->getID(), $user->fields['profiles_id']);
        $this->assertEquals($child_entity_id, $user->fields['entities_id']);
    }

    public function testReapplyRightRulesSetsRootEntityAsDefaultEntityOfFullStructureUser()
    {
        $this->login();
        $profile = $this->createItem(\Profile::class, ['name' => __FUNCTION__]);

        // Rule that assigns the profile on the root entity, and uses it as default entity
        $user = $this->createUserMatchingRightRule(
            __FUNCTION__,
            [],
            [
                'profiles_id'          => $profile->getID(),
                'entities_id'          => 0,
                'is_recursive'         => 1,
                '_entities_id_default' => 0,
            ]
        );

        // "Full structure" default entity is stored as NULL
        $this->updateItem(User::class, $user->getID(), ['entities_id' => -1], ['entities_id']);
        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertNull($user->fields['entities_id']);

        $this->assertTrue($user->reapplyRightRules());

        // NULL and 0 must not be considered as equal: the root entity must be persisted as default entity
        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertSame(0, $user->fields['entities_id']);
    }

    public function testReapplyRightRulesReportsRejectedUpdate()
    {
        $this->login();
        $root_entity_id = $this->getTestRootEntity(true);
        $profile        = $this->createItem(\Profile::class, ['name' => __FUNCTION__]);

        // Rule that sets a default profile and disables the user
        $user = $this->createUserMatchingRightRule(
            __FUNCTION__,
            [
                'is_active' => 1,
                // Target user has more rights than the acting user
                '_profiles_id' => getItemByTypeName(\Profile::class, 'Super-Admin', true),
                '_entities_id' => $root_entity_id,
                '_is_recursive' => 1,
            ],
            [
                'profiles_id'          => $profile->getID(),
                'entities_id'          => $root_entity_id,
                '_profiles_id_default' => $profile->getID(),
                'is_active'            => 0,
            ]
        );
        $profiles_id = $user->fields['profiles_id'];

        // `is_active` is protected, the acting user is not allowed to change it: the whole update is rejected
        $this->login('tech', 'tech');
        $this->assertFalse($user->reapplyRightRules());
        $this->hasSessionMessages(ERROR, ['You are not allowed to update the following fields: is_active']);

        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertEquals(1, $user->fields['is_active']);
        $this->assertEquals($profiles_id, $user->fields['profiles_id']);
    }

    public static function getFriendlyNameFieldsProvider()
    {
        return [
            [
                'input' => [
                    'name' => 'login_only',
                ],
                'names_format' => User::REALNAME_BEFORE,
                'expected' => 'login_only',
            ],
            [
                'input' => [
                    'name'      => 'firstname_only',
                    'firstname' => 'firstname',
                ],
                'names_format' => User::REALNAME_BEFORE,
                'expected' => 'firstname',
            ],
            [
                'input' => [
                    'name'      => 'lastname_only',
                    'realname'  => 'lastname',
                ],
                'names_format' => User::REALNAME_BEFORE,
                'expected' => 'lastname',
            ],
            [
                'input' => [
                    'name'      => 'firstname_lastname',
                    'firstname' => 'firstname',
                    'realname'  => 'lastname',
                ],
                'names_format' => User::REALNAME_BEFORE,
                'expected' => 'lastname firstname',
            ],
            [
                'input' => [
                    'name' => 'login_only',
                ],
                'names_format' => User::FIRSTNAME_BEFORE,
                'expected' => 'login_only',
            ],
            [
                'input' => [
                    'name'      => 'firstname_only',
                    'firstname' => 'firstname',
                ],
                'names_format' => User::FIRSTNAME_BEFORE,
                'expected' => 'firstname',
            ],
            [
                'input' => [
                    'name'      => 'lastname_only',
                    'realname'  => 'lastname',
                ],
                'names_format' => User::FIRSTNAME_BEFORE,
                'expected' => 'lastname',
            ],
            [
                'input' => [
                    'name'      => 'firstname_lastname',
                    'firstname' => 'firstname',
                    'realname'  => 'lastname',
                ],
                'names_format' => User::FIRSTNAME_BEFORE,
                'expected' => 'firstname lastname',
            ],
        ];
    }

    #[DataProvider('getFriendlyNameFieldsProvider')]
    public function testGetFriendlyNameFields(
        array $input,
        int $names_format,
        string $expected
    ) {
        global $DB;

        \Config::setConfigurationValues('core', ['names_format' => $names_format]);

        $user = $this->createItem('User', $input);

        $query = [
            'SELECT' => [
                User::getFriendlyNameFields(),
            ],
            'FROM' => [
                User::getTable(),
            ],
            'WHERE' => [
                'id' => $user->fields['id'],
            ],
        ];
        $result = $DB->request($query)->current();
        $this->assertSame($expected, $result['name']);
    }

    public function testChangeAuthMethod()
    {
        global $DB;

        $this->login();
        $user = $this->createItem(User::class, [
            'name' => 'testChangeAuthMethod',
            'password' => 'testChangeAuthMethod123',
            'password2' => 'testChangeAuthMethod123',
        ], ['password', 'password2']);
        $this->assertTrue(User::changeAuthMethod([$user->getID()], \Auth::DB_GLPI));
        // Password should not be empty since the auth method isn't different
        $it = $DB->request([
            'SELECT' => ['password', 'authtype', 'auths_id'],
            'FROM'   => User::getTable(),
            'WHERE'  => ['id' => $user->getID()],
        ])->current();
        $this->assertNotEmpty($it['password']);
        $this->assertEquals(\Auth::DB_GLPI, $it['authtype']);
        $this->assertEquals(0, $it['auths_id']);

        $this->assertTrue(User::changeAuthMethod([$user->getID()], \Auth::LDAP, 1));
        // Password should be empty
        $it = $DB->request([
            'SELECT' => ['password', 'authtype', 'auths_id'],
            'FROM'   => User::getTable(),
            'WHERE'  => ['id' => $user->getID()],
        ])->current();
        $this->assertEmpty($it['password']);
        $this->assertEquals(\Auth::LDAP, $it['authtype']);
        $this->assertEquals(1, $it['auths_id']);

        $this->assertTrue($DB->update(
            User::getTable(),
            ['password' => 'testChangeAuthMethod123'],
            ['id' => $user->getID()]
        ));
        $this->assertTrue(User::changeAuthMethod([$user->getID()], \Auth::LDAP, 2));
        // Changing servers of the same type should also empty the password
        $it = $DB->request([
            'SELECT' => ['password', 'authtype', 'auths_id'],
            'FROM'   => User::getTable(),
            'WHERE'  => ['id' => $user->getID()],
        ])->current();
        $this->assertEmpty($it['password']);
        $this->assertEquals(\Auth::LDAP, $it['authtype']);
        $this->assertEquals(2, $it['auths_id']);

        // Check with same LDAP server again to ensure password preservation isn't just for DB_GLPI, even though the other core auth types don't store passwords in the DB
        $this->assertTrue($DB->update(
            User::getTable(),
            ['password' => 'testChangeAuthMethod123'],
            ['id' => $user->getID()]
        ));
        $this->assertTrue(User::changeAuthMethod([$user->getID()], \Auth::LDAP, 2));
        $it = $DB->request([
            'SELECT' => ['password', 'authtype', 'auths_id'],
            'FROM'   => User::getTable(),
            'WHERE'  => ['id' => $user->getID()],
        ])->current();
        $this->assertNotEmpty($it['password']);
        $this->assertEquals(\Auth::LDAP, $it['authtype']);
        $this->assertEquals(2, $it['auths_id']);
    }

    public static function onlyAdministatorsCanEnableDebugModeInPreferencesProvider(): iterable
    {
        yield [
            'user' => 'glpi',
            'can_toggle_debug_mode' => true,
        ];
        yield [
            'user' => 'tech',
            'can_toggle_debug_mode' => false,
        ];
        yield [
            'user' => 'normal',
            'can_toggle_debug_mode' => false,
        ];
        yield [
            'user' => 'post-only',
            'can_toggle_debug_mode' => false,
        ];
    }

    #[DataProvider('onlyAdministatorsCanEnableDebugModeInPreferencesProvider')]
    public function testOnlyAdministatorsCanEnableDebugModeInPreferences(
        string $user,
        bool $can_toggle_debug_mode
    ): void {
        // Act: login as user and edit user preferences
        $this->login($user);
        (new User())->update([
            'id' => \Session::getLoginUserID(),
            'use_mode' => \Session::DEBUG_MODE,
        ]);

        // Assert: check if debug mode was enabled
        $this->assertEquals(
            $can_toggle_debug_mode,
            $_SESSION['glpi_use_mode'] === \Session::DEBUG_MODE
        );
    }

    public static function ssoEmailsProvider(): iterable
    {
        yield 'first email contains count' => [
            ['accounting@example.com'],
            ['accounting@example.com'],
        ];

        yield 'later email contains count and is duplicated' => [
            ['alice@example.com', 'accounting@example.com', 'accounting@example.com'],
            ['alice@example.com', 'accounting@example.com'],
        ];
    }

    #[DataProvider('ssoEmailsProvider')]
    public function testGetFromSSOPreservesEmailAddresses(array $emails, array $expected_emails): void
    {
        global $CFG_GLPI;

        $this->login();
        $user = $this->createItem(User::class, [
            'name'     => $this->getUniqueString(),
            'authtype' => \Auth::EXTERNAL,
        ]);

        foreach ($emails as $index => $email) {
            $slot = $index + 1;
            $server_key = "HTTP_SSO_TEST_EMAIL{$slot}";
            $CFG_GLPI["email{$slot}_ssofield"] = $server_key;
            $_SERVER[$server_key] = $email;
        }

        $sso_user = new User();
        $sso_user->fields['name'] = $user->fields['name'];

        $this->assertTrue($sso_user->getFromSSO());
        $this->assertEqualsCanonicalizing($expected_emails, $sso_user->fields['_emails']);
    }

    // Test rule rights apply when user logs in from SSO
    public function testGetFromSSOAndRightRules()
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $this->login();

        // Backup original SSO configuration
        $original_config = [];
        $sso_fields = [
            'realname_ssofield' => 'HTTP_REAL_NAME',
            'firstname_ssofield' => 'HTTP_FIRST_NAME',
            'email1_ssofield' => 'HTTP_EMAIL',
            'title_ssofield' => 'HTTP_TITLE',
            'category_ssofield' => 'HTTP_CATEGORY',
        ];

        foreach ($sso_fields as $config_key => $server_key) {
            $original_config[$config_key] = $CFG_GLPI[$config_key] ?? '';
            $CFG_GLPI[$config_key] = $server_key;
        }

        // Create a test group for the rule
        $group = $this->createItem('Group', [
            'name' => 'SSO Test Group',
            'comment' => 'Group for SSO testing',
        ]);
        $group_id = $group->getID();

        // Create a right rule that assigns Admin profile and root entity based on group membership
        $rule_right = $this->createItem('RuleRight', [
            'name' => 'SSO Test Rule - Admin Profile Assignment',
            'is_active' => 1,
            'sub_type' => 'RuleRight',
            'match' => 'AND',
            'condition' => 0,
        ]);
        $rule_id = $rule_right->getID();

        // Add criteria: if user is member of our test group
        $rule_criteria = $this->createItem('RuleCriteria', [
            'rules_id' => $rule_id,
            'criteria' => '_groups_id',
            'condition' => 0, // is
            'pattern' => $group_id,
        ]);
        $criteria_id = $rule_criteria->getID();

        // Add action: assign Admin profile
        $admin_profile_id = getItemByTypeName('Profile', 'Super-Admin', true);
        $rule_action = $this->createItem('RuleAction', [
            'rules_id' => $rule_id,
            'action_type' => 'assign',
            'field' => 'profiles_id',
            'value' => $admin_profile_id,
        ]);
        $action_id = $rule_action->getID();

        // Add action: assign to root entity (entity 0)
        $entity_action = $this->createItem('RuleAction', [
            'rules_id' => $rule_id,
            'action_type' => 'assign',
            'field' => 'entities_id',
            'value' => 0,
        ]);
        $entity_action_id = $entity_action->getID();

        // Create a user and simulate SSO authentication
        $user = new User();
        $username = 'sso_test_user_' . mt_rand();

        // Simulate SSO server variables
        $_SERVER['HTTP_REAL_NAME'] = 'Test';
        $_SERVER['HTTP_FIRST_NAME'] = 'SSO';
        $_SERVER['HTTP_EMAIL'] = 'sso.test@example.com';
        $_SERVER['HTTP_TITLE'] = 'Administrator';
        $_SERVER['HTTP_CATEGORY'] = 'IT Staff';

        // Create the user with basic information
        $user = $this->createItem('User', [
            'name' => $username,
            'authtype' => \Auth::EXTERNAL,
        ]);
        $user_id = $user->getID();

        // Add user to the test group to trigger the rule
        $group_user = $this->createItem('Group_User', [
            'users_id' => $user_id,
            'groups_id' => $group_id,
            'is_dynamic' => 1,
        ]);
        $group_user_id = $group_user->getID();

        // Simulate the SSO authentication process
        $sso_result = $user->getFromSSO();
        $this->assertTrue($sso_result);

        $this->assertEquals("0", $user->fields["_ldap_rules"]["rules_entities_rights"][0][0]); // entities_id
        $this->assertEquals($admin_profile_id, $user->fields["_ldap_rules"]["rules_entities_rights"][0][1]); // profiles_id
    }

    /**
     * Non-regression: willProcessRuleRight() must be called after processAllRules() in getFromSSO()
     * so that Profile_User records are actually created after the Auth::login() update cycle.
     */
    public function testGetFromSSOAppliesRightRulesOnUpdate(): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $this->login();

        $root_entity_id = $this->getTestRootEntity(true);

        // Minimal SSO config: expose at least the login field via a server variable.
        $original_sso_config = $CFG_GLPI['name_ssofield'] ?? '';
        $CFG_GLPI['name_ssofield'] = 'HTTP_SSO_LOGIN';

        // Rule: TYPE = EXTERNAL → assign Super-Admin profile on root entity.
        $rule = $this->createItem(\RuleRight::class, [
            'name'      => __FUNCTION__,
            'is_active' => 1,
            'sub_type'  => 'RuleRight',
            'match'     => 'AND',
            'condition' => 0,
        ]);

        $this->createItem(\RuleCriteria::class, [
            'rules_id'  => $rule->getID(),
            'criteria'  => 'TYPE',
            'condition' => \Rule::PATTERN_IS,
            'pattern'   => \Auth::EXTERNAL,
        ]);

        $profile_id = getItemByTypeName(\Profile::class, 'Super-Admin', true);
        $this->createItem(\RuleAction::class, [
            'rules_id'    => $rule->getID(),
            'action_type' => 'assign',
            'field'       => 'profiles_id',
            'value'       => $profile_id,
        ]);
        $this->createItem(\RuleAction::class, [
            'rules_id'    => $rule->getID(),
            'action_type' => 'assign',
            'field'       => 'entities_id',
            'value'       => $root_entity_id,
        ]);

        // Create the user as an external (SSO) user.
        $user = $this->createItem(User::class, [
            'name'     => $this->getUniqueString(),
            'authtype' => \Auth::EXTERNAL,
        ]);

        // Simulate the SSO server variable so getFromSSO() can populate user fields.
        $_SERVER['HTTP_SSO_LOGIN'] = $user->fields['name'];

        $user->getFromSSO();

        // _ldap_rules must be set so that applyRightRules() will run.
        $this->assertArrayHasKey('_ldap_rules', $user->fields, '_ldap_rules not set by processAllRules()');
        $this->assertNotEmpty($user->fields['_ldap_rules']['rules_entities_rights']);

        // Simulate Auth::login() update cycle (copies fields, calls update).
        $input = $user->fields;
        unset($input['api_token'], $input['cookie_token'], $input['password_forget_token'], $input['personal_token']);
        $user->update($input);

        // The profile must now be assigned in Profile_User.
        $profile_users = Profile_User::getUserProfiles($user->getID());
        $this->assertArrayHasKey($profile_id, $profile_users, 'Profile_User record not created after SSO login rule processing');

        // Cleanup: restore SSO config.
        $CFG_GLPI['name_ssofield'] = $original_sso_config;
        unset($_SERVER['HTTP_SSO_LOGIN']);
    }

    /**
     * The TreeBrowse list is available for users, but user categories are not hierarchical.
     * This test ensures results can be fetched properly even for flat results.
     * @return void
     */
    public function testGetTreeCategoryList()
    {
        $this->login();

        $cat1 = $this->createItem(UserCategory::class, [
            'name' => __FUNCTION__ . '_1',
        ]);
        $cat2 = $this->createItem(UserCategory::class, [
            'name' => __FUNCTION__ . '_2',
        ]);

        $this->createItem(User::class, [
            'name' => __FUNCTION__ . '_cat1',
            'usercategories_id' => $cat1->getID(),
        ]);
        $this->createItem(User::class, [
            'name' => __FUNCTION__ . '_cat2',
            'usercategories_id' => $cat2->getID(),
        ]);

        $tree = User::getTreeCategoryList(User::class, [
            'itemtype' => User::class,
            'browse' => 1,
            'export_all' => true,
        ]);
        $this->assertCount(3, $tree);
        $this->assertStringStartsWith(__FUNCTION__ . '_1', $tree[1]['title']);
        $this->assertStringStartsWith(__FUNCTION__ . '_2', $tree[0]['title']);
    }

    /**
     * Verify that getFromLDAPGroupDiscret() routes to the cached path only when
     * batch mode is enabled and the LDAP_MATCHING_RULE_IN_CHAIN OID is present.
     *
     * The cached path queries GLPI groups from DB (no LDAP call when DB is empty)
     * and returns true, while the standard path returns false when
     * group_member_field is empty.
     */
    #[RequiresPhpExtension('ldap')]
    public function testGetFromLDAPGroupDiscretChainOidRouting(): void
    {
        $this->login();

        // Create an AuthLDAP entry to get a real, unique auth_id so the static
        // cache inside getFromLDAPGroupDiscretCached stays isolated per test run.
        $auth = $this->createItem(AuthLDAP::class, [
            'name'    => $this->getUniqueString(),
            'host'    => '127.0.0.1',
            'basedn'  => 'dc=example,dc=com',
        ]);

        $ldap_method_base = [
            'id'               => $auth->getID(),
            'basedn'           => 'dc=example,dc=com',
            'condition'        => '',
            'pagesize'         => 0,
            'group_field'      => 'member',
            'use_dn'           => 1,
            'group_condition'  => '',
            'login_field'      => 'uid',
        ];

        $user = new User();

        // Empty group_member_field → early false (no LDAP server needed).
        $result = $this->callPrivateMethod(
            $user,
            'getFromLDAPGroupDiscret',
            null,
            array_merge($ldap_method_base, ['group_member_field' => '']),
            'uid=testuser,dc=example,dc=com',
            'testuser'
        );
        $this->assertFalse($result);

        // CHAIN OID present + batch mode + group_field set → cached path → true.
        // No groups with ldap_group_dn exist in DB, so no ldap_search is fired.
        $result = $this->callPrivateMethod(
            $user,
            'getFromLDAPGroupDiscret',
            null,
            array_merge($ldap_method_base, [
                'group_member_field' => 'member:' . AuthLDAP::MATCHING_RULE_IN_CHAIN_OID,
            ]),
            'uid=testuser,dc=example,dc=com',
            'testuser',
            true
        );
        $this->assertTrue($result);
        $this->assertEmpty($user->fields['_groups'] ?? []);
    }

    /**
     * Verify that getFromLDAPGroupDiscretCached() reads group assignments from
     * its static cache on subsequent calls, skipping DB and LDAP queries.
     *
     * Strategy: pre-seed the cache via the first call (DB empty → no ldap_search),
     * then add a group to DB and call again — the cached path must ignore the new
     * DB row and still return no groups, proving the static cache is effective.
     */
    #[RequiresPhpExtension('ldap')]
    public function testGetFromLDAPGroupDiscretCachedUsesStaticCache(): void
    {
        $this->login();

        $auth = $this->createItem(AuthLDAP::class, [
            'name'    => $this->getUniqueString(),
            'host'    => '127.0.0.1',
            'basedn'  => 'dc=example,dc=com',
        ]);

        $ldap_method = [
            'id'               => $auth->getID(),
            'basedn'           => 'dc=example,dc=com',
            'condition'        => '',
            'pagesize'         => 0,
            'group_field'      => 'member',
            'group_member_field' => 'member:' . AuthLDAP::MATCHING_RULE_IN_CHAIN_OID,
            'use_dn'           => 1,
            'group_condition'  => '',
            'login_field'      => 'uid',
        ];

        $userdn = 'uid=cachetest,dc=example,dc=com';

        $user1 = new User();

        // First call — DB has no groups with ldap_group_dn, cache is primed as empty.
        $result = $this->callPrivateMethod(
            $user1,
            'getFromLDAPGroupDiscret',
            null,
            $ldap_method,
            $userdn,
            'cachetest',
            true
        );
        $this->assertTrue($result);
        $this->assertEmpty($user1->fields['_groups'] ?? []);

        // Add a group to DB between the two calls.
        $this->createItem(Group::class, [
            'name'          => $this->getUniqueString(),
            'entities_id'   => $this->getTestRootEntity(true),
            'ldap_group_dn' => 'cn=admins,dc=example,dc=com',
        ]);

        $user2 = new User();

        // Second call with same auth_id — cache hit, DB group is NOT picked up.
        $result = $this->callPrivateMethod(
            $user2,
            'getFromLDAPGroupDiscret',
            null,
            $ldap_method,
            $userdn,
            'cachetest',
            true
        );
        $this->assertTrue($result);
        $this->assertEmpty($user2->fields['_groups'] ?? []);
    }

    public function testKeepDbConnectionAliveSkipsQueryWhenRecentActivity(): void
    {
        global $DB;

        $db_mock = $this->createMock(DBmysql::class);
        $db_mock->expects($this->never())->method('getVersion');

        $original_db = $DB;
        $DB = $db_mock;
        try {
            $last_db_activity = time();
            $result = $this->callPrivateMethod(new User(), 'keepDbConnectionAlive', $last_db_activity);
        } finally {
            $DB = $original_db;
        }

        $this->assertSame($last_db_activity, $result);
    }

    public function testKeepDbConnectionAlivePingsDbWhenIdleTooLong(): void
    {
        global $DB;

        $db_mock = $this->createMock(DBmysql::class);
        $db_mock->expects($this->once())->method('getVersion');

        $original_db = $DB;
        $DB = $db_mock;
        try {
            $before_call = time();
            $result = $this->callPrivateMethod(new User(), 'keepDbConnectionAlive', $before_call - 3600);
        } finally {
            $DB = $original_db;
        }

        $this->assertGreaterThanOrEqual($before_call, $result);
    }

    public function testIsValidUserForEntity(): void
    {
        $this->login();

        $root_entity_id   = $this->getTestRootEntity(true);
        $child1_entity_id = getItemByTypeName('Entity', '_test_child_1', true);
        $child2_entity_id = getItemByTypeName('Entity', '_test_child_2', true);
        $profile_id       = getItemByTypeName('Profile', 'Self-Service', true);

        // Active user with profile in root entity
        $valid_user = $this->createItem(User::class, [
            'name'          => $this->getUniqueString(),
            '_profiles_id'  => $profile_id,
            '_entities_id'  => $root_entity_id,
        ]);
        $this->assertTrue(User::isValidUserForEntity($valid_user->getID(), $root_entity_id));

        // Inactive user with profile in root entity
        $inactive_user = $this->createItem(User::class, [
            'name'          => $this->getUniqueString(),
            'is_active'     => 0,
            '_profiles_id'  => $profile_id,
            '_entities_id'  => $root_entity_id,
        ]);
        $this->assertFalse(User::isValidUserForEntity($inactive_user->getID(), $root_entity_id));

        // User with profile in child_1 only: valid for child_1, not for child_2
        $child1_user = $this->createItem(User::class, [
            'name'          => $this->getUniqueString(),
            '_profiles_id'  => $profile_id,
            '_entities_id'  => $child1_entity_id,
        ]);
        $this->assertTrue(User::isValidUserForEntity($child1_user->getID(), $child1_entity_id));
        $this->assertFalse(User::isValidUserForEntity($child1_user->getID(), $child2_entity_id));

        // User with recursive profile in root entity: valid for child entities
        $recursive_user = $this->createItem(User::class, [
            'name'          => $this->getUniqueString(),
            '_profiles_id'  => $profile_id,
            '_entities_id'  => $root_entity_id,
            '_is_recursive' => 1,
        ]);
        $this->assertTrue(User::isValidUserForEntity($recursive_user->getID(), $child1_entity_id));
    }

    public function testShowItemsFilters(): void
    {
        $this->login();

        $user = getItemByTypeName(User::class, TU_USER);
        $other_user = $this->createItem(User::class, [
            'name'      => $this->getUniqueString(),
            'realname'  => 'OtherUserRealname',
            '_profiles_id'  => getItemByTypeName('Profile', 'Self-Service', true),
            '_entities_id'  => $this->getTestRootEntity(true),
            '_is_recursive' => 1,
        ]);
        $this->createItem(Computer::class, [
            'name'        => 'Computer used by test user',
            'entities_id' => $this->getTestRootEntity(true),
            'users_id'    => $user->getID(),
        ]);

        $render = function (array $get) use ($user): string {
            $_GET = $get;
            ob_start();
            $user->showItems(false);
            $output = ob_get_clean();
            $_GET = [];
            return $output;
        };

        // Filter row is closed by default
        $output = $render([]);
        $this->assertStringContainsString('Computer used by test user', $output);
        $this->assertStringNotContainsString('filter_row', $output);

        // Non array filters are ignored
        $output = $render(['filters' => 'invalid']);
        $this->assertStringContainsString('Computer used by test user', $output);
        $this->assertStringNotContainsString('filter_row', $output);

        // Users and groups filters are AJAX dropdowns, other users are not listed in the page
        $output = $render(['filters' => ['active' => 1]]);
        $this->assertStringContainsString('filter_row', $output);
        $this->assertStringContainsString('name="filters[users][]"', $output);
        $this->assertStringContainsString('getDropdownUsers.php', $output);
        $this->assertStringContainsString('name="filters[group][]"', $output);
        $this->assertStringNotContainsString('OtherUserRealname', $output);

        // Users filter is applied
        $output = $render(['filters' => ['active' => 1, 'users' => [$user->getID()]]]);
        $this->assertStringContainsString('Computer used by test user', $output);

        $output = $render(['filters' => ['active' => 1, 'users' => [$other_user->getID()]]]);
        $this->assertStringNotContainsString('Computer used by test user', $output);
        $this->assertStringContainsString('OtherUserRealname', $output);

        // Users the viewer cannot see are ignored
        $hidden_user = $this->createItem(User::class, [
            'name'          => $this->getUniqueString(),
            'realname'      => 'HiddenUserRealname',
            '_profiles_id'  => getItemByTypeName('Profile', 'Self-Service', true),
            '_entities_id'  => getItemByTypeName('Entity', '_test_child_2', true),
            '_is_recursive' => 0,
        ]);
        $this->setEntity('_test_child_1', false);
        $output = $render(['filters' => ['active' => 1, 'users' => [$hidden_user->getID()]]]);
        $this->assertStringNotContainsString('HiddenUserRealname', $output);
    }

    public function testShowItemsForUserWithoutAuthorization(): void
    {
        $this->login();

        $user = $this->createItem(User::class, [
            'name'      => $this->getUniqueString(),
            'is_active' => 0,
        ]);
        $this->assertTrue((new Profile_User())->deleteByCriteria(['users_id' => $user->getID()], true));
        $this->assertTrue($user->getFromDB($user->getID()));
        $this->assertSame([], Profile_User::getUserEntities($user->getID()));

        $child1_entity_id = getItemByTypeName('Entity', '_test_child_1', true);
        $child2_entity_id = getItemByTypeName('Entity', '_test_child_2', true);
        foreach ([$child1_entity_id => 'Computer in child 1', $child2_entity_id => 'Computer in child 2'] as $entity_id => $name) {
            $this->createItem(Computer::class, [
                'name'          => $name,
                'entities_id'   => $entity_id,
                'users_id'      => $user->getID(),
                'users_id_tech' => $user->getID(),
            ]);
        }
        $this->createItem(Computer::class, [
            'name'         => 'Recursive computer in parent entity',
            'entities_id'  => $this->getTestRootEntity(true),
            'is_recursive' => 1,
            'users_id'     => $user->getID(),
        ]);

        $render = function (bool $tech, array $get = []) use ($user): string {
            $_GET = $get;
            ob_start();
            $user->showItems($tech);
            $output = ob_get_clean();
            $_GET = [];
            return $output;
        };

        // Items assigned to the user are displayed, as in the search engine, whatever the user authorizations
        foreach ([false, true] as $tech) {
            $output = $render($tech);
            $this->assertStringContainsString('Computer in child 1', $output);
            $this->assertStringContainsString('Computer in child 2', $output);
        }

        // Entity filter lists the entities of the found items and is applied
        $output = $render(false, ['filters' => ['active' => 1, 'entity' => [$child1_entity_id]]]);
        $this->assertStringContainsString('Computer in child 1', $output);
        $this->assertStringNotContainsString('Computer in child 2', $output);
        $this->assertStringContainsString('_test_child_2', $output);

        // Selected entity remains in the filter choices when other filters exclude its items
        $output = $render(false, ['filters' => ['active' => 1, 'entity' => [$child1_entity_id], 'name' => 'Computer in child 2']]);
        $this->assertStringNotContainsString('Computer in child 1', $output);
        $this->assertStringNotContainsString('Computer in child 2</a>', $output);
        $this->assertStringContainsString('_test_child_1', $output);

        // Items are restricted to the entities of the viewer
        $this->setEntity('_test_child_1', false);
        foreach ([false, true] as $tech) {
            $output = $render($tech);
            $this->assertStringContainsString('Computer in child 1', $output);
            $this->assertStringNotContainsString('Computer in child 2', $output);
            $this->assertStringNotContainsString('_test_child_2', $output);
        }

        // Entity filter on an entity the viewer cannot access is ignored
        $output = $render(false, ['filters' => ['active' => 1, 'entity' => [$child2_entity_id]]]);
        $this->assertStringContainsString('Computer in child 1', $output);
        $this->assertStringNotContainsString('Computer in child 2', $output);

        // Recursive item of a parent entity is visible, and its entity can be used as filter
        $output = $render(false);
        $this->assertStringContainsString('Recursive computer in parent entity', $output);
        $output = $render(false, ['filters' => ['active' => 1, 'entity' => [$this->getTestRootEntity(true)]]]);
        $this->assertStringContainsString('Recursive computer in parent entity', $output);
        $this->assertStringNotContainsString('Computer in child 1', $output);
    }

    public static function canUpdateOwnPasswordProvider(): iterable
    {
        yield 'Administrator can\'t update his own password without filling the current password' => [
            'can_update_users' => true,
            'input' => [
                'password' => 'new password',
                'password2' => 'new password',
            ],
            'expected' => false,
            'expected_session_message' => 'You must input your current password.',
        ];
        yield 'Non administrator can\'t update his own password without filling the current password' => [
            'can_update_users' => false,
            'input' => [
                'password' => 'new password',
                'password2' => 'new password',
            ],
            'expected' => false,
            'expected_session_message' => 'You must input your current password.',
        ];

        yield 'Administrator can update his own password if he fills the current password' => [
            'can_update_users' => true,
            'input' => [
                'current_password' => 'password',
                'password' => 'new password',
                'password2' => 'new password',
            ],
            'expected' => true,
        ];
        yield 'Non administrator can update his own password if he fills the current password' => [
            'can_update_users' => false,
            'input' => [
                'current_password' => 'password',
                'password' => 'new password',
                'password2' => 'new password',
            ],
            'expected' => true,
        ];

        yield 'Administrator can\'t update his own password if he fills an invalid current password' => [
            'can_update_users' => true,
            'input' => [
                'current_password' => 'not_password',
                'password' => 'new password',
                'password2' => 'new password',
            ],
            'expected' => false,
            'expected_session_message' => 'The current password does not match.',
        ];
        yield 'Non administrator can\'t update his own password if he fills an invalid current password' => [
            'can_update_users' => false,
            'input' => [
                'current_password' => 'not_password',
                'password' => 'new password',
                'password2' => 'new password',
            ],
            'expected' => false,
            'expected_session_message' => 'The current password does not match.',
        ];
    }

    #[DataProvider('canUpdateOwnPasswordProvider')]
    public function testCanUpdateOwnPassword(
        bool $can_update_users,
        array $input,
        bool $expected,
        ?string $expected_session_message = null,
    ) {
        // Act: create a user with the specified rights
        $profile = $this->createItem(\Profile::class, [
            'name' => 'My profile',
            'interface' => 'central',
        ]);
        $this->addRightToProfile(
            'My profile',
            User::$rightname,
            $can_update_users ? UPDATE : 0,
        );
        $user = $this->createItem(User::class, [
            'name'          => "My user",
            'password'      => 'password',
            'password2'     => 'password',
            'profiles_id'   => $profile->getID(),
            '_profiles_id'  => $profile->getID(),
            '_entities_id'  => $this->getTestRootEntity(only_id: true),
            '_is_recursive' => true,
        ], ['password', 'password2']);

        // Act: try to update his own password
        $this->login("My user");
        $success = $user->update(['id' => $user->getID(), ...$input]);
        $password_match = password_verify($input['password'], $user->fields['password']);

        // Assert: the update behaved as expected
        $this->assertEquals($expected, $success);
        $this->assertEquals($expected, $password_match);
        if ($expected_session_message !== null) {
            $this->hasSessionMessageThatContains($expected_session_message, ERROR);
        }
    }

    public function testDefaultProfileHavingMoreRightsIsNotGrantedOnCreation(): void
    {
        // --- arrange ---
        $this->login();
        $super_admin_id = getItemByTypeName(\Profile::class, 'Super-Admin', true);
        $this->updateItem(\Profile::class, $super_admin_id, ['is_default' => 1]);
        $this->restrictActiveProfileRights(['profile' => READ | UPDATE, 'user' => READ | CREATE]);
        assert(!\Profile::currentUserHaveMoreRightThan([$super_admin_id]), 'The delegated profile manager must have fewer rights than the Super-Admin default profile.');

        // --- act ---
        $user = $this->createItem(User::class, ['name' => __FUNCTION__]);

        // --- assert ---
        $this->hasSessionMessages(WARNING, ['The default profile has more rights than yours, it has not been assigned.']);
        $this->assertSame(0, countElementsInTable(Profile_User::getTable(), ['users_id' => $user->getID(), 'profiles_id' => $super_admin_id]));
    }

    public function testDefaultProfileHavingLessRightsIsGrantedOnCreation(): void
    {
        // --- arrange ---
        $this->login();
        $self_service_id = getItemByTypeName(\Profile::class, 'Self-Service', true);
        $this->updateItem(\Profile::class, $self_service_id, ['is_default' => 1]);
        $this->restrictActiveProfileRights(['profile' => READ | UPDATE, 'user' => READ | CREATE]);
        assert(\Profile::currentUserHaveMoreRightThan([$self_service_id]), 'The delegated profile manager must have more rights than the Self-Service default profile.');

        // --- act ---
        $user = $this->createItem(User::class, ['name' => __FUNCTION__]);

        // --- assert ---
        // Exactly one authorization (Profile_User row) links the new user to Self-Service: the default-profile fallback still grants a profile with fewer rights than the creator's.
        $this->assertSame(1, countElementsInTable(Profile_User::getTable(), ['users_id' => $user->getID(), 'profiles_id' => $self_service_id]));
    }

    /**
     * Turn the active profile into a delegated profile manager: only the given rights, nothing else (no `config`).
     * No `profile` CREATE should be given: its holders are considered above all profiles.
     *
     * @param array<string, int> $rights
     */
    private function restrictActiveProfileRights(array $rights): void
    {
        foreach (array_keys(\ProfileRight::getAllPossibleRights()) as $name) {
            $_SESSION['glpiactiveprofile'][$name] = $rights[$name] ?? 0;
        }
    }
}
