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

use Dropdown;
use Entity;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Tests\DbTestCase;
use Reminder;
use ReminderTranslation;
use Rule;
use RuleCriteria;
use RuleTicket;
use Session;
use Throwable;
use Ticket;
use TicketValidation;
use User;

use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class ViewSubItemAjaxTest extends DbTestCase
{
    private const SECRET_COMMENT = 'Secret approval justification';

    /**
     * @param array<string, mixed> $post
     */
    private function callViewSubItemAjax(array $post): string
    {
        $_POST = $post;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/viewsubitem.php';
            return ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            $_POST = [];
        }
    }

    private function createTicketValidation(): TicketValidation
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        return $this->createItem(TicketValidation::class, [
            'tickets_id'         => $ticket->getID(),
            'itemtype_target'    => User::class,
            'items_id_target'    => getItemByTypeName(User::class, 'glpi', true),
            'comment_submission' => self::SECRET_COMMENT,
        ]);
    }

    public function testSelfServiceCannotReadApprovalOfUnreadableTicket(): void
    {
        $validation = $this->createTicketValidation();

        $this->login('post-only', 'postonly');
        $this->assertFalse((new Ticket())->can($validation->fields['tickets_id'], READ));

        // Ticket as parent
        $output = $this->callViewSubItemAjax([
            'type'       => TicketValidation::class,
            'parenttype' => Ticket::class,
            'tickets_id' => $validation->fields['tickets_id'],
            'id'         => $validation->getID(),
        ]);
        $this->assertStringNotContainsString(self::SECRET_COMMENT, $output);
        $this->assertStringContainsString('Access denied', $output);

        // Any existing item as parent (here the root entity)
        $output = $this->callViewSubItemAjax([
            'type'        => TicketValidation::class,
            'parenttype'  => Entity::class,
            'entities_id' => 0,
            'id'          => $validation->getID(),
        ]);
        $this->assertStringNotContainsString(self::SECRET_COMMENT, $output);
        $this->assertStringContainsString('Access denied', $output);
    }

    public function testApprovalFormChecksReadRight(): void
    {
        $validation = $this->createTicketValidation();

        $this->login('post-only', 'postonly');

        $this->expectException(AccessDeniedHttpException::class);
        (new TicketValidation())->showForm($validation->getID(), ['parent' => new Ticket()]);
    }

    public function testAuthorizedUserCanReadApproval(): void
    {
        $validation = $this->createTicketValidation();

        $output = $this->callViewSubItemAjax([
            'type'       => TicketValidation::class,
            'parenttype' => Ticket::class,
            'tickets_id' => $validation->fields['tickets_id'],
            'id'         => $validation->getID(),
        ]);
        $this->assertStringContainsString(self::SECRET_COMMENT, $output);
        $this->assertStringNotContainsString('Access denied', $output);

        // New approval form
        $output = $this->callViewSubItemAjax([
            'type'       => TicketValidation::class,
            'parenttype' => Ticket::class,
            'tickets_id' => $validation->fields['tickets_id'],
            'id'         => -1,
        ]);
        $this->assertStringNotContainsString('Access denied', $output);
        $this->assertStringContainsString('comment_submission', $output);
    }

    public function testAuthorizedUserCanReadRuleCriterion(): void
    {
        $this->login();

        $rule = $this->createItem(RuleTicket::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
            'sub_type'    => RuleTicket::class,
            'match'       => 'AND',
            'condition'   => RuleTicket::ONADD,
        ]);
        $criterion = $this->createItem(RuleCriteria::class, [
            'rules_id'  => $rule->getID(),
            'criteria'  => 'name',
            'condition' => Rule::PATTERN_CONTAIN,
            'pattern'   => 'pattern_' . __FUNCTION__,
        ]);

        $output = $this->callViewSubItemAjax([
            'type'       => RuleCriteria::class,
            'parenttype' => RuleTicket::class,
            'rules_id'   => $rule->getID(),
            'id'         => $criterion->getID(),
        ]);
        $this->assertStringNotContainsString('Access denied', $output);
        $this->assertStringContainsString('pattern_' . __FUNCTION__, $output);
    }

    public function testReminderOwnerWithPersonalRightCanReadOwnTranslation(): void
    {
        $this->login();

        $reminder = $this->createItem(Reminder::class, [
            'name'     => __FUNCTION__,
            'text'     => __FUNCTION__,
            'users_id' => Session::getLoginUserID(),
        ]);
        $translation = $this->createItem(ReminderTranslation::class, [
            'reminders_id' => $reminder->getID(),
            'language'     => 'fr_FR',
            'name'         => 'translated_' . __FUNCTION__,
            'text'         => 'translated_' . __FUNCTION__,
            'users_id'     => Session::getLoginUserID(),
        ]);

        // Personal reminders only, without the READ right
        $_SESSION['glpiactiveprofile']['reminder_public'] = CREATE | UPDATE | Reminder::PERSONAL;

        $output = $this->callViewSubItemAjax([
            'type'         => ReminderTranslation::class,
            'parenttype'   => Reminder::class,
            'reminders_id' => $reminder->getID(),
            'id'           => $translation->getID(),
        ]);
        $this->assertStringNotContainsString('Access denied', $output);
        $this->assertStringContainsString('translated_' . __FUNCTION__, $output);
    }

    public function testExistingReminderTranslationLanguageCannotBeChanged(): void
    {
        $this->login();

        $reminder = $this->createItem(Reminder::class, [
            'name'     => __FUNCTION__,
            'text'     => __FUNCTION__,
            'users_id' => Session::getLoginUserID(),
        ]);
        $fr_translation = $this->createItem(ReminderTranslation::class, [
            'reminders_id' => $reminder->getID(),
            'language'     => 'fr_FR',
            'name'         => 'fr_' . __FUNCTION__,
            'text'         => 'fr_' . __FUNCTION__,
            'users_id'     => Session::getLoginUserID(),
        ]);
        $this->createItem(ReminderTranslation::class, [
            'reminders_id' => $reminder->getID(),
            'language'     => 'en_GB',
            'name'         => 'en_' . __FUNCTION__,
            'text'         => 'en_' . __FUNCTION__,
            'users_id'     => Session::getLoginUserID(),
        ]);

        // Session in the language of the other translation
        $_SESSION['glpilanguage'] = 'en_GB';

        $output = $this->callViewSubItemAjax([
            'type'         => ReminderTranslation::class,
            'parenttype'   => Reminder::class,
            'reminders_id' => $reminder->getID(),
            'id'           => $fr_translation->getID(),
        ]);
        $this->assertStringContainsString('fr_' . __FUNCTION__, $output);
        $this->assertStringContainsString(Dropdown::getLanguageName('fr_FR'), $output);
        $this->assertDoesNotMatchRegularExpression('/name=["\']language["\']/', $output);

        // The language is still selectable when creating a translation
        $output = $this->callViewSubItemAjax([
            'type'         => ReminderTranslation::class,
            'parenttype'   => Reminder::class,
            'reminders_id' => $reminder->getID(),
            'id'           => -1,
        ]);
        $this->assertMatchesRegularExpression('/name=["\']language["\']/', $output);
    }
}
