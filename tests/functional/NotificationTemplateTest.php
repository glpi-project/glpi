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
use NotificationTarget;
use NotificationTargetTicket;
use NotificationTemplate;
use PHPUnit\Framework\Attributes\DataProvider;
use Ticket;
use TicketTask;
use User;

/* Test for inc/notificationtemplate.class.php */

class NotificationTemplateTest extends DbTestCase
{
    public function testClone()
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => 'notificationtemplates_id',
            'FROM'   => \NotificationTemplateTranslation::getTable(),
            'LIMIT'  => 1,
        ]);

        $data = $iterator->current();
        $template = new NotificationTemplate();
        $template->getFromDB($data['notificationtemplates_id']);
        $added = $template->clone();
        $this->assertGreaterThan(0, (int) $added);

        $clonedTemplate = new NotificationTemplate();
        $this->assertTrue($clonedTemplate->getFromDB($added));

        unset($template->fields['id']);
        unset($template->fields['name']);
        unset($template->fields['date_creation']);
        unset($template->fields['date_mod']);

        unset($clonedTemplate->fields['id']);
        unset($clonedTemplate->fields['name']);
        unset($clonedTemplate->fields['date_creation']);
        unset($clonedTemplate->fields['date_mod']);

        $this->assertSame($clonedTemplate->fields, $template->fields);
    }

    public static function linksProvider(): iterable
    {
        global $CFG_GLPI;

        $base_url = $CFG_GLPI['url_base'];

        yield [
            'content' => <<<HTML
Relative link from GLPI: <a href="/">GLPI index</a>
HTML,
            'expected' => <<<HTML
Relative link from GLPI: <a href="{$base_url}/">GLPI index</a>
HTML,
        ];

        yield [
            'content' => <<<HTML
Relative link from GLPI: <a href="/front/computer.php?id=2" title="Computer 2">Computer</a>
HTML,
            'expected' => <<<HTML
Relative link from GLPI: <a href="{$base_url}/front/computer.php?id=2" title="Computer 2">Computer</a>
HTML,
        ];

        yield [
            'content' => <<<HTML
Absolute link from GLPI: <a href="{$base_url}/front/computer.php?id=2" title="Computer 2">Computer</a>
HTML,
            'expected' => <<<HTML
Absolute link from GLPI: <a href="{$base_url}/front/computer.php?id=2" title="Computer 2">Computer</a>
HTML,
        ];

        yield [
            'content' => <<<HTML
External link from GLPI: <a href="https://faq.teclib.com/01_getting_started/getting_started/" title="Faq">Faq</a>
HTML,
            'expected' => <<<HTML
External link from GLPI: <a href="https://faq.teclib.com/01_getting_started/getting_started/" title="Faq">Faq</a>
HTML,
        ];

        yield [
            'content' => <<<HTML
External link without protocol from GLPI: <a href="//faq.teclib.com/01_getting_started/getting_started/" title="Faq">Faq</a>
HTML,
            'expected' => <<<HTML
External link without protocol from GLPI: <a href="//faq.teclib.com/01_getting_started/getting_started/" title="Faq">Faq</a>
HTML,
        ];
    }

    #[DataProvider('linksProvider')]
    public function testConvertRelativeGlpiLinksToAbsolute(
        string $content,
        string $expected
    ): void {
        $instance = new NotificationTemplate();
        $result = $this->callPrivateMethod($instance, 'convertRelativeGlpiLinksToAbsolute', $content, true);
        $this->assertEquals($expected, $result);
    }

    public function testTemplateDataIsAdaptedToTimezone(): void
    {
        $this->login();
        $this->setCurrentTime('2025-07-22 10:00:00');

        $entity_id = $this->getTestRootEntity(true);
        $user_id = getItemByTypeName(User::class, TU_USER, true);

        $ticket = $this->createItem(
            Ticket::class,
            [
                'name'             => __FUNCTION__,
                'content'          => __FUNCTION__,
                'entities_id'      => $entity_id,
                '_users_id_assign' => $user_id,
            ]
        );

        $task = $this->createItem(
            TicketTask::class,
            [
                'state'         => \Planning::TODO,
                'tickets_id'    => $ticket->getID(),
                'actiontime'    => HOUR_TIMESTAMP,
                'content'       => __FUNCTION__,
                'users_id_tech' => $user_id,
                'date'          => '2025-07-23 09:00:00',
            ]
        );

        $user_infos = [
            'language' => 'en_GB',
            'additionnaloption' => [
                'usertype' => NotificationTarget::GLPI_USER,
            ],
            'username' => TU_USER,
            'email' => 'mail@example.com',
        ];

        $target = new NotificationTargetTicket($entity_id, 'new', $ticket, []);

        $template = getItemByTypeName(NotificationTemplate::class, 'Tickets');

        // Check generated dates without timezone
        $tid = $template->getTemplateByLanguage($target, $user_infos, 'new', ['item' => $ticket]);
        $notification_data = $template->getDataToSend($target, $tid, 'mail@example.com', $user_infos, []);

        $this->assertStringContainsString('Opening date : 2025-07-22 10:00', $notification_data['content_text']);
        $this->assertStringContainsString('[2025-07-23 09:00]', $notification_data['content_text']);

        // Check generated dates with a specific timezone
        $user_infos['additionnaloption']['timezone'] = 'Pacific/Fiji'; // +12 hours
        $tid = $template->getTemplateByLanguage($target, $user_infos, 'new', ['item' => $ticket]);
        $notification_data = $template->getDataToSend($target, $tid, 'mail@example.com', $user_infos, []);

        $this->assertStringContainsString('Opening date : 2025-07-22 22:00', $notification_data['content_text']);
        $this->assertStringContainsString('[2025-07-23 21:00]', $notification_data['content_text']);
    }

    public function testKnowbasePaletteColorsAreResolvedInMails(): void
    {
        $this->login();

        $entity_id = $this->getTestRootEntity(true);
        $ticket = $this->createItem(
            Ticket::class,
            [
                'name'        => __FUNCTION__,
                // As inserted from a knowledge base article ("Use this entry").
                'content'     => '<p><span style="color: var(--glpi-kb-text-blue, #295AB9); background-color: var(--glpi-kb-background-red, #FEDBD8)">colored</span></p>',
                'entities_id' => $entity_id,
            ]
        );

        $user_infos = [
            'language' => 'en_GB',
            'additionnaloption' => [
                'usertype' => NotificationTarget::GLPI_USER,
            ],
            'username' => TU_USER,
            'email' => 'mail@example.com',
        ];
        $target = new NotificationTargetTicket($entity_id, 'new', $ticket, []);
        $template = getItemByTypeName(NotificationTemplate::class, 'Tickets');
        $tid = $template->getTemplateByLanguage($target, $user_infos, 'new', ['item' => $ticket]);
        $notification_data = $template->getDataToSend($target, $tid, 'mail@example.com', $user_infos, []);

        $this->assertStringContainsString('color: #295AB9; background-color: #FEDBD8', $notification_data['content_html']);
        $this->assertStringNotContainsString('var(--glpi-kb-', $notification_data['content_html']);
    }

    public static function signatureSeparatorProvider(): iterable
    {
        yield 'no separator when signature is empty' => [
            'signature' => '',
            'expect_separator' => false,
        ];
        yield 'no separator when signature is whitespace only' => [
            'signature' => "  \n  ",
            'expect_separator' => false,
        ];
        yield 'separator present when signature is set' => [
            'signature' => 'GLPI Helpdesk',
            'expect_separator' => true,
        ];
    }

    #[DataProvider('signatureSeparatorProvider')]
    public function testSignatureSeparatorOmittedWhenEmpty(
        string $signature,
        bool $expect_separator
    ): void {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Test ticket for notification signature',
            'content'     => 'Test content',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $template = getItemByTypeName(NotificationTemplate::class, 'Tickets');
        $this->assertInstanceOf(NotificationTemplate::class, $template);

        $target = NotificationTarget::getInstance($ticket, 'new');
        $this->assertInstanceOf(NotificationTarget::class, $target);

        $infos = [
            'language'          => 'en_GB',
            'additionnaloption' => ['usertype' => NotificationTarget::GLPI_USER],
        ];

        $template->resetComputedTemplates();
        $template->setSignature($signature);
        $tid = $template->getTemplateByLanguage($target, $infos, 'new');
        $this->assertNotFalse($tid);

        $data = $template->templates_by_languages[$tid];

        if ($expect_separator) {
            $this->assertStringContainsString("\n-- \n", $data['content_text']);
            $this->assertStringContainsString("<br><br>-- ", $data['content_html']);
        } else {
            $this->assertStringNotContainsString("\n-- \n", $data['content_text']);
            $this->assertStringNotContainsString("<br><br>-- ", $data['content_html']);
        }
    }

    public static function processIfProvider(): iterable
    {
        yield 'condition with an apostrophe' => [
            'template' => "##IFproblem.action=Mise à jour d'une tâche##UPDATED##ENDIFproblem.action##",
            'data'     => ['##problem.action##' => htmlspecialchars("Mise à jour d'une tâche")],
            'expected' => 'UPDATED',
        ];

        yield 'condition without special characters' => [
            'template' => '##IFproblem.action=Nouvelle tâche##CREATED##ENDIFproblem.action##',
            'data'     => ['##problem.action##' => htmlspecialchars('Nouvelle tâche')],
            'expected' => 'CREATED',
        ];

        yield 'condition with an ampersand' => [
            'template' => '##IFcategory.name=R&D##MATCH##ENDIFcategory.name##',
            'data'     => ['##category.name##' => htmlspecialchars('R&D')],
            'expected' => 'MATCH',
        ];

        yield 'condition with angle brackets' => [
            'template' => '##IFticket.title=<urgent>##MATCH##ENDIFticket.title##',
            'data'     => ['##ticket.title##' => htmlspecialchars('<urgent>')],
            'expected' => 'MATCH',
        ];

        yield 'non-matching condition' => [
            'template' => "##IFproblem.action=Mise à jour d'une tâche##UPDATED##ENDIFproblem.action##",
            'data'     => ['##problem.action##' => htmlspecialchars('Nouvelle tâche')],
            'expected' => '',
        ];

        yield 'IF/ELSE block with an apostrophe' => [
            'template' => "##IFproblem.action=Mise à jour d'une tâche##UPDATED##ENDIFproblem.action####ELSEproblem.action##OTHER##ENDELSEproblem.action##",
            'data'     => ['##problem.action##' => htmlspecialchars('Nouvelle tâche')],
            'expected' => 'OTHER',
        ];

        yield 'several IF blocks' => [
            'template' => "##IFproblem.action=Nouvelle tâche##CREATED##ENDIFproblem.action####IFproblem.action=Mise à jour d'une tâche##UPDATED##ENDIFproblem.action##",
            'data'     => ['##problem.action##' => htmlspecialchars("Mise à jour d'une tâche")],
            'expected' => 'UPDATED',
        ];

        yield 'existence check' => [
            'template' => '##IFticket.category##HAS-CATEGORY##ENDIFticket.category##',
            'data'     => ['##ticket.category##' => htmlspecialchars('Hardware')],
            'expected' => 'HAS-CATEGORY',
        ];

        yield 'existence check with an empty value' => [
            'template' => '##IFticket.category##HAS-CATEGORY##ENDIFticket.category##',
            'data'     => ['##ticket.category##' => ''],
            'expected' => '',
        ];
    }

    #[DataProvider('processIfProvider')]
    public function testProcessIf(string $template, array $data, string $expected): void
    {
        $this->assertEquals($expected, NotificationTemplate::processIf($template, $data));
    }
}
