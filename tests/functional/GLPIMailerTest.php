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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Transport\NullTransport;

/* Test for inc/notificationmailing.class.php .class.php */

class GLPIMailerTest extends DbTestCase
{
    public static function valideAddressProvider()
    {
        return [
            // Test local part
            ["!#$%&+-=?^_`.{|}~@localhost.dot", true],
            ["test.test@localhost.dot", true],
            ["test..test@localhost.dot", false],
            [".test.test@localhost.dot", false],
            ["test.test.@localhost.dot", false],
            ["aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa@localhost.dot", true],
            ["aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa@localhost.dot", true],

            // Test domain part
            ["user", false],
            ["user@localhost", true],
            ["user@localhost.dot", true],
            ["user@localhost.1", true],
            ["user@127.0.0.1", true],
            ["user@[127.0.0.1]", true],
            ["user@[IPv6:2001:db8:1ff::a0b:dbd0]", true],
            ["user@local-host", true],
            ["user@local-host-", false],
            ["user@-local-host", false],
            ["test@aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.dot", true],
            ["test@aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.dot", false],
            ["test@aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa", false],
            ["abcd'efgh@example.com", true],

            // Test UTF-8 characters (RFC 6531)
            ["josé@example.com", true],
            ["françois@example.fr", true],
            ["müller@example.de", true],
            ["andré.garcía@example.es", true],
            ["jürgen_øvergård@example.no", true],
            ["andré+tag@example.com", true],
            ["user@josé.example.com", true],
            ["user@münchen.de", true],
            ["user@café.fr", true],
            ["test@ñoño.es", true],
            ["naïve@example.com", true],
            ["søren@example.dk", true],
            ["björk@example.is", true],
            ["déjà-vu@example.com", true],
            ["user_123@mötörhead.com", true],
            ["用户@example.com", true],
            ["тест@example.ru", true],
            ["משתמש@example.com", true],
            ["user@例え.jp", true],
        ];
    }

    #[DataProvider('valideAddressProvider')]
    public function testValidateAddress($address, $is_valid)
    {
        $mailer = new \GLPIMailer();

        $this->assertEquals($is_valid, $mailer->validateAddress($address));
    }

    public function testBuildDsn()
    {
        global $CFG_GLPI;

        //backup configuration
        $bkp_mode = $CFG_GLPI['smtp_mode'];
        $bkp_host = $CFG_GLPI['smtp_host'];
        $bkp_port = $CFG_GLPI['smtp_port'];
        $bkp_user = $CFG_GLPI['smtp_username'];
        $bkp_pass = $CFG_GLPI['smtp_passwd'];
        $bkp_check_certif = $CFG_GLPI['smtp_check_certificate'];

        $mailer = new \GLPIMailer();
        $this->assertSame('native://default', $mailer::buildDsn(true));
        $this->assertSame('native://default', $mailer::buildDsn(false));

        $CFG_GLPI['smtp_mode'] = MAIL_SMTP;
        $CFG_GLPI['smtp_port'] = 123;
        $CFG_GLPI['smtp_host'] = 'myhost.com';
        $CFG_GLPI['smtp_username'] = 'myuser';
        $CFG_GLPI['smtp_passwd'] = (new \GLPIKey())->encrypt('mypass');
        $this->assertSame('smtp://myuser:mypass@myhost.com:123', $mailer::buildDsn(true));
        $this->assertSame('smtp://myuser:********@myhost.com:123', $mailer::buildDsn(false));

        //reset values
        $CFG_GLPI['smtp_mode'] = $bkp_mode;
        $CFG_GLPI['smtp_host'] = $bkp_host;
        $CFG_GLPI['smtp_port'] = $bkp_port;
        $CFG_GLPI['smtp_username'] = $bkp_user;
        $CFG_GLPI['smtp_passwd'] = $bkp_pass;
        $CFG_GLPI['smtp_check_certificate'] = $bkp_check_certif;
    }

    /**
     * @return iterable<string, array{int, ?string}>
     */
    public static function senderProvider(): iterable
    {
        yield 'PHP' => [MAIL_MAIL, null];
        yield 'SMTP' => [MAIL_SMTP, 'sender@example.org'];
        yield 'SMTP+SSL' => [MAIL_SMTPSSL, 'sender@example.org'];
        yield 'SMTP+TLS' => [MAIL_SMTPTLS, 'sender@example.org'];
        yield 'SMTP+OAUTH' => [MAIL_SMTPOAUTH, 'sender@example.org'];
    }

    #[DataProvider('senderProvider')]
    public function testSenderIsOnlyUsedForSmtp(int $mode, ?string $expected_sender): void
    {
        global $CFG_GLPI;

        $bkp_mode = $CFG_GLPI['smtp_mode'];
        $bkp_sender = $CFG_GLPI['smtp_sender'];

        $CFG_GLPI['smtp_mode'] = $mode;
        $CFG_GLPI['smtp_sender'] = 'sender@example.org';
        try {
            $mailer = new \GLPIMailer(new NullTransport());
            $this->assertSame($expected_sender, $mailer->getEmail()->getSender()?->getAddress());
        } finally {
            $CFG_GLPI['smtp_mode'] = $bkp_mode;
            $CFG_GLPI['smtp_sender'] = $bkp_sender;
        }
    }
}
