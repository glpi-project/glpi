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

namespace tests\units;

use Glpi\System\Status\StatusChecker;
use Glpi\Tests\DbTestCase;
use MailCollector;
use OAuthApplication;
use OAuthAuthorization;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Integration of the OAuth applications in the mail collector form.
 */
class MailCollectorOAuthFormTest extends DbTestCase
{
    private function createApplication(): OAuthApplication
    {
        $application = $this->createItem(OAuthApplication::class, [
            'name'          => 'Gmail ' . $this->getUniqueString(),
            'is_active'     => 1,
            'provider'      => OAuthApplication::GOOGLE,
            'client_id'     => 'my-client-id',
            'client_secret' => 'my-secret',
        ], ['client_secret']);

        foreach (['support@example.com', 'helpdesk@example.com'] as $email) {
            $this->createItem(OAuthAuthorization::class, [
                'oauthapplications_id' => $application->getID(),
                'type'                 => OAuthAuthorization::TYPE_IMAP,
                'email'                => $email,
            ]);
        }
        // SMTP authorizations cannot be used to collect emails.
        $this->createItem(OAuthAuthorization::class, [
            'oauthapplications_id' => $application->getID(),
            'type'                 => OAuthAuthorization::TYPE_SMTP,
            'email'                => 'smtp-only@example.com',
        ]);

        return $application;
    }

    private function renderForm(MailCollector $collector): Crawler
    {
        ob_start();
        $collector->showForm($collector->isNewItem() ? -1 : $collector->getID());
        return new Crawler(ob_get_clean());
    }

    private function isHidden(Crawler $field): bool
    {
        return in_array('d-none', explode(' ', (string) $field->closest('.form-field')?->attr('class')), true);
    }

    public function testOAuthApplicationIsAServerType(): void
    {
        $this->login();

        $application = $this->createApplication();
        $type = '/' . OAuthApplication::PROTOCOL_PREFIX . $application->getID();

        $collector = new MailCollector();
        $collector->getEmpty();
        $crawler = $this->renderForm($collector);

        $option = $crawler->filter('select[name="server_type"] option[value="' . $type . '"]');
        $this->assertCount(1, $option);
        $this->assertSame($application->fields['name'], $option->text());

        // Login and password are displayed until an OAuth application is selected.
        $this->assertFalse($this->isHidden($crawler->filter('input[name="login"]')));
        $this->assertFalse($this->isHidden($crawler->filter('input[name="passwd"]')));
        $this->assertTrue($this->isHidden($crawler->filter('select[name="_oauth_login_' . $application->getID() . '"]')));
    }

    public function testOAuthCollectorLoginIsAnAuthorizedMailbox(): void
    {
        $this->login();

        $application = $this->createApplication();

        $collector = $this->createItem(MailCollector::class, [
            'name'      => 'OAuth collector',
            'host'      => '{imap.gmail.com:993/' . OAuthApplication::PROTOCOL_PREFIX . $application->getID() . '/ssl}INBOX',
            'login'     => 'support@example.com',
            'is_active' => 0,
        ], ['host']);

        $crawler = $this->renderForm($collector);

        // The login is picked among the IMAP authorized mailboxes, the password is useless.
        $select = $crawler->filter('select[name="_oauth_login_' . $application->getID() . '"]');
        $this->assertCount(1, $select);
        $this->assertFalse($this->isHidden($select));
        $this->assertSame(
            ['', 'helpdesk@example.com', 'support@example.com'],
            $select->filter('option')->each(static fn(Crawler $option) => $option->attr('value'))
        );
        $this->assertSame('support@example.com', $select->filter('option[selected]')->attr('value'));

        $this->assertTrue($this->isHidden($crawler->filter('input[name="login"]')));
        $this->assertSame('support@example.com', $crawler->filter('input[name="login"]')->attr('value'));
        $this->assertTrue($this->isHidden($crawler->filter('input[name="passwd"]')));

        // A new mailbox can be authorized from the form.
        $button = $crawler->filter('button[data-glpi-oauth-authorize="' . $application->getID() . '"]');
        $this->assertCount(1, $button);
    }

    public function testCollectorOfAnInactiveApplicationIsKept(): void
    {
        $this->login();

        $application = $this->createApplication();
        $type = OAuthApplication::PROTOCOL_PREFIX . $application->getID();
        $host = '{imap.gmail.com:993/' . $type . '/ssl}INBOX';

        $collector = $this->createItem(MailCollector::class, [
            'name'      => 'OAuth collector',
            'host'      => $host,
            'login'     => 'support@example.com',
            'is_active' => 0,
        ], ['host']);

        $this->updateItem(OAuthApplication::class, $application->getID(), ['is_active' => 0]);

        // The server type is still displayed and selected.
        $crawler = $this->renderForm($collector);
        $option = $crawler->filter('select[name="server_type"] option[value="/' . $type . '"]');
        $this->assertCount(1, $option);
        $this->assertSame($application->fields['name'] . ' (inactive)', $option->text());
        $this->assertNotNull($option->attr('selected'));

        // The receiver can still be saved, without losing its server type.
        $this->updateItem(MailCollector::class, $collector->getID(), [
            'name'        => 'Renamed OAuth collector',
            'mail_server' => 'imap.gmail.com',
            'server_port' => '993',
            'server_type' => '/' . $type,
            'server_ssl'     => '/ssl',
            'server_mailbox' => 'INBOX',
        ], ['mail_server', 'server_port', 'server_type', 'server_ssl', 'server_mailbox']);
        $this->assertTrue($collector->getFromDB($collector->getID()));
        $this->assertSame($host, $collector->fields['host']);

        // The collect explains why it fails.
        $this->expectExceptionMessage('The OAuth application of this mails receiver is not active.');
        $collector->connect();
    }

    public function testPublicStatusDoesNotDiscloseTheMailbox(): void
    {
        $application = $this->createApplication();

        // The mailbox is not authorized: the connection fails before reaching the server.
        $collector = $this->createItem(MailCollector::class, [
            'name'      => 'OAuth collector',
            'host'      => '{imap.gmail.com:993/' . OAuthApplication::PROTOCOL_PREFIX . $application->getID() . '/ssl}INBOX',
            'login'     => 'private-mailbox@example.com',
            'is_active' => 1,
        ], ['host']);

        $public = $this->getMailCollectorStatus(true)['servers']['GLPI_COLLECTOR_' . $collector->getID()];
        $this->assertSame(StatusChecker::STATUS_PROBLEM, $public['status']);
        $this->assertSame('Unable to connect to the mail server', $public['status_msg']);

        $private = $this->getMailCollectorStatus(false)['servers']['OAuth collector'];
        $this->assertStringContainsString('private-mailbox@example.com', $private['status_msg']);
    }

    /**
     * The database status check opens a new connection, which would not see the data of the
     * test transaction: the database is considered as available instead.
     *
     * @return array<string, mixed>
     */
    private function getMailCollectorStatus(bool $public_only): array
    {
        StatusChecker::resetInstance();
        $cached_status = new \ReflectionProperty(StatusChecker::class, 'cached_status');
        $cached_status->setValue(null, ['db' => [
            'status'   => StatusChecker::STATUS_OK,
            'main'     => ['status' => StatusChecker::STATUS_OK],
            'replicas' => ['status' => StatusChecker::STATUS_NO_DATA, 'servers' => []],
        ]]);

        try {
            return StatusChecker::getMailCollectorStatus($public_only);
        } finally {
            StatusChecker::resetInstance();
        }
    }

    public function testAuthorizeButtonRequiresTheRightToUpdateTheApplication(): void
    {
        $this->login();

        $application = $this->createApplication();

        $collector = new MailCollector();
        $collector->getEmpty();

        $_SESSION['glpiactiveprofile'][OAuthApplication::$rightname] = READ;
        $crawler = $this->renderForm($collector);
        $this->assertCount(0, $crawler->filter('button[data-glpi-oauth-authorize="' . $application->getID() . '"]'));

        $_SESSION['glpiactiveprofile'][OAuthApplication::$rightname] = READ | UPDATE;
        $crawler = $this->renderForm($collector);
        $this->assertCount(1, $crawler->filter('button[data-glpi-oauth-authorize="' . $application->getID() . '"]'));
    }

    public function testOAuthApplicationsRequireTheRightToViewThem(): void
    {
        $this->login();

        $application = $this->createApplication();
        $type = '/' . OAuthApplication::PROTOCOL_PREFIX . $application->getID();

        $oauth_collector = $this->createItem(MailCollector::class, [
            'name'      => 'OAuth collector',
            'host'      => '{imap.gmail.com:993' . $type . '/ssl}INBOX',
            'login'     => 'support@example.com',
            'is_active' => 0,
        ], ['host']);
        $imap_collector = $this->createItem(MailCollector::class, [
            'name'      => 'IMAP collector',
            'host'      => '{imap.example.com:993/imap/ssl}INBOX',
            'login'     => 'imap@example.com',
            'is_active' => 0,
        ], ['host']);

        $_SESSION['glpiactiveprofile'][OAuthApplication::$rightname] = 0;

        // Neither the OAuth applications nor their authorized mailboxes are listed in the form.
        $collector = new MailCollector();
        $collector->getEmpty();
        $crawler = $this->renderForm($collector);
        $this->assertCount(0, $crawler->filter('select[name="server_type"] option[value="' . $type . '"]'));
        $this->assertCount(0, $crawler->filter('select[name="_oauth_login_' . $application->getID() . '"]'));
        $this->assertStringNotContainsString('helpdesk@example.com', $crawler->html());

        // The current server type of an OAuth receiver is still displayed, without the other mailboxes.
        $crawler = $this->renderForm($oauth_collector);
        $this->assertCount(1, $crawler->filter('select[name="server_type"] option[value="' . $type . '"]'));
        $this->assertCount(0, $crawler->filter('select[name="_oauth_login_' . $application->getID() . '"]'));
        $this->assertStringNotContainsString('helpdesk@example.com', $crawler->html());

        // An OAuth receiver can be neither updated nor purged, the other receivers can.
        $this->assertFalse($oauth_collector->canUpdateItem());
        $this->assertFalse($oauth_collector->canPurgeItem());
        $this->assertTrue($imap_collector->canUpdateItem());
        $this->assertTrue($imap_collector->canPurgeItem());

        // An OAuth application cannot be used as server type.
        $collector = new MailCollector();
        $this->assertFalse($collector->add([
            'name'           => 'New OAuth collector',
            'mail_server'    => 'imap.gmail.com',
            'server_port'    => '993',
            'server_type'    => $type,
            'server_ssl'     => '/ssl',
            'server_mailbox' => 'INBOX',
            'login'          => 'helpdesk@example.com',
        ]));
        $this->hasSessionMessages(ERROR, ['You are not allowed to use an OAuth application as server type.']);

        $imap_host = $imap_collector->fields['host'];
        $this->assertFalse($imap_collector->update([
            'id'   => $imap_collector->getID(),
            'host' => '{imap.gmail.com:993' . $type . '/ssl}INBOX',
        ]));
        $this->hasSessionMessages(ERROR, ['You are not allowed to use an OAuth application as server type.']);
        $this->assertTrue($imap_collector->getFromDB($imap_collector->getID()));
        $this->assertSame($imap_host, $imap_collector->fields['host']);
    }
}
