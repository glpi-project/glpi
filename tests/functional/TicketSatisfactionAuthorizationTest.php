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

use Change;
use ChangeSatisfaction;
use CommonITILObject;
use CommonITILSatisfaction;
use Glpi\Api\APIRest;
use Glpi\Api\HL\Middleware\InternalAuthMiddleware;
use Glpi\Search\Provider\SQLProvider;
use Glpi\Tests\HLAPITestCase;
use ReflectionClass;
use Session;
use Ticket;
use TicketSatisfaction;

class TicketSatisfactionAuthorizationTest extends HLAPITestCase
{
    private function createSurveyFixtures(?int $requester_a = null): array
    {
        $glpi_id = getItemByTypeName('User', 'glpi', true);
        $this->loginWeb('glpi', 'glpi');
        $entity_a = getItemByTypeName('Entity', '_test_child_1', true);
        $entity_b = getItemByTypeName('Entity', '_test_child_2', true);

        $ticket_a = $this->createItem(Ticket::class, [
            'entities_id' => $entity_a,
            'name' => __FUNCTION__ . ' ticket A',
            'content' => __FUNCTION__ . ' content A',
            'solvedate' => $_SESSION['glpi_currenttime'],
            'status' => CommonITILObject::CLOSED,
            'users_id_recipient' => $glpi_id,
            '_users_id_requester' => $requester_a ?? $glpi_id,
            '_skip_auto_assign' => true,
        ], ['content']);
        $ticket_b = $this->createItem(Ticket::class, [
            'entities_id' => $entity_b,
            'name' => __FUNCTION__ . ' ticket B',
            'content' => __FUNCTION__ . ' content B',
            'solvedate' => $_SESSION['glpi_currenttime'],
            'status' => CommonITILObject::CLOSED,
            'users_id_recipient' => $glpi_id,
            '_skip_auto_assign' => true,
        ], ['content']);
        $survey_a = $this->createItem(TicketSatisfaction::class, [
            'tickets_id' => $ticket_a->getID(),
            'type' => CommonITILSatisfaction::TYPE_INTERNAL,
            'date_begin' => $_SESSION['glpi_currenttime'],
            'satisfaction' => 5,
            'comment' => 'secret comment A',
        ]);
        $survey_b = $this->createItem(TicketSatisfaction::class, [
            'tickets_id' => $ticket_b->getID(),
            'type' => CommonITILSatisfaction::TYPE_INTERNAL,
            'date_begin' => $_SESSION['glpi_currenttime'],
            'satisfaction' => 1,
            'comment' => 'secret comment B',
        ]);

        return [$entity_a, $entity_b, $ticket_a, $ticket_b, $survey_a, $survey_b];
    }

    public function testSelfServiceCannotReadOtherSurveysViaApi(): void
    {
        [$entity_a, $entity_b, $ticket_a, $ticket_b, $survey_a, $survey_b] = $this->createSurveyFixtures();

        // Self-Service user restricted to entity A only, actor of no ticket
        $this->loginWeb('post-only', 'postonly');
        $_SESSION['glpiactiveprofile']['ticket'] = CommonITILObject::READMY;
        $_SESSION['glpiactiveprofile']['change'] = 0;
        Session::changeActiveEntities($entity_a, false);
        $_SESSION['glpigroups'] = [];

        $survey_a_item = new TicketSatisfaction();
        $this->assertTrue($survey_a_item->getFromDBByCrit(['tickets_id' => $ticket_a->getID()]));

        // Survey of another user's ticket: even in own entity, must not be viewable
        $this->assertFalse($survey_a_item->can($ticket_a->getID(), READ));
        $this->assertFalse($survey_a_item->canViewItem());

        $survey_b_item = new TicketSatisfaction();
        $this->assertTrue($survey_b_item->getFromDBByCrit(['tickets_id' => $ticket_b->getID()]));
        $this->assertFalse($survey_b_item->can($ticket_b->getID(), READ));
        $this->assertFalse($survey_b_item->canViewItem());

        // Search engine default criteria must not be empty (previously no restriction at all)
        $criteria = SQLProvider::getDefaultWhereCriteria(TicketSatisfaction::class);
        $this->assertNotEmpty($criteria);

        // High-Level API GraphQL: survey list must not leak surveys of other users/entities
        $this->graphql->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->graphql->call('query { TicketSatisfaction { id rating comment ticket { id } } }', function ($call) use ($survey_a, $survey_b) {
            $call->response
                ->isOK()
                ->data('TicketSatisfaction', function ($surveys) use ($survey_a, $survey_b) {
                    $ids = array_map('intval', array_column($surveys, 'id'));
                    $this->assertNotContains((int) $survey_a->fields['id'], $ids);
                    $this->assertNotContains((int) $survey_b->fields['id'], $ids);
                });
        });
    }

    public function testRequesterCanReadOwnSurvey(): void
    {
        $postonly_id = getItemByTypeName('User', 'post-only', true);
        [$entity_a, $entity_b, $ticket_a, $ticket_b, $survey_a, $survey_b] = $this->createSurveyFixtures($postonly_id);

        $this->loginWeb('post-only', 'postonly');
        $_SESSION['glpiactiveprofile']['ticket'] = CommonITILObject::READMY;
        $_SESSION['glpiactiveprofile']['change'] = 0;
        Session::changeActiveEntities($entity_a, false);
        $_SESSION['glpigroups'] = [];

        $survey_a_item = new TicketSatisfaction();
        $this->assertTrue($survey_a_item->getFromDBByCrit(['tickets_id' => $ticket_a->getID()]));
        $this->assertTrue($survey_a_item->canViewItem());

        $this->graphql->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->graphql->call('query { TicketSatisfaction { id rating comment ticket { id } } }', function ($call) use ($survey_a, $survey_b) {
            $call->response
                ->isOK()
                ->data('TicketSatisfaction', function ($surveys) use ($survey_a, $survey_b) {
                    $by_id = array_column($surveys, null, 'id');
                    $this->assertArrayHasKey((int) $survey_a->fields['id'], $by_id);
                    $this->assertArrayNotHasKey((int) $survey_b->fields['id'], $by_id);
                    $this->assertEquals(5, $by_id[$survey_a->fields['id']]['rating']);
                    $this->assertEquals('secret comment A', $by_id[$survey_a->fields['id']]['comment']);
                });
        });
    }

    public function testReadAllUserStillSeesSurveysInActiveEntity(): void
    {
        [$entity_a, $entity_b, $ticket_a, $ticket_b, $survey_a, $survey_b] = $this->createSurveyFixtures();

        $this->loginWeb('tech', 'tech');
        $_SESSION['glpiactiveprofile']['ticket'] = CommonITILObject::READALL;
        $_SESSION['glpiactiveprofile']['change'] = 0;
        Session::changeActiveEntities($entity_a, false);
        $_SESSION['glpigroups'] = [];

        $survey_a_item = new TicketSatisfaction();
        $this->assertTrue($survey_a_item->getFromDBByCrit(['tickets_id' => $ticket_a->getID()]));
        $this->assertTrue($survey_a_item->canViewItem());

        $survey_b_item = new TicketSatisfaction();
        $this->assertTrue($survey_b_item->getFromDBByCrit(['tickets_id' => $ticket_b->getID()]));
        // Entity B is not in active entities
        $this->assertFalse($survey_b_item->canViewItem());

        // Legacy API getItems via reflection should only return the survey of entity A
        $api = (new ReflectionClass(APIRest::class))->newInstanceWithoutConstructor();
        $get_items = (new ReflectionClass(APIRest::class))->getMethod('getItems');
        $total = 0;
        $items = $get_items->invokeArgs($api, [TicketSatisfaction::class, ['get_hateoas' => false], &$total]);
        $returned_tickets = array_map(static fn($item) => (int) $item['tickets_id'], $items);
        $this->assertContains((int) $ticket_a->getID(), $returned_tickets);
        $this->assertNotContains((int) $ticket_b->getID(), $returned_tickets);

        // Legacy API getItem on entity B survey must be refused. Since messageRightError exits,
        // verify through the same authorization check getItem uses.
        $this->assertFalse($survey_b_item->can($ticket_b->getID(), READ));
    }

    public function testChangeSatisfactionAuthorization(): void
    {
        $glpi_id = getItemByTypeName('User', 'glpi', true);
        $this->loginWeb('glpi', 'glpi');
        $entity_a = getItemByTypeName('Entity', '_test_child_1', true);
        $entity_b = getItemByTypeName('Entity', '_test_child_2', true);

        $change_a = $this->createItem(Change::class, [
            'entities_id' => $entity_a,
            'name' => __FUNCTION__ . ' change A',
            'content' => __FUNCTION__ . ' content A',
            'users_id_recipient' => $glpi_id,
            '_skip_auto_assign' => true,
        ], ['content']);
        $change_b = $this->createItem(Change::class, [
            'entities_id' => $entity_b,
            'name' => __FUNCTION__ . ' change B',
            'content' => __FUNCTION__ . ' content B',
            'users_id_recipient' => $glpi_id,
            '_skip_auto_assign' => true,
        ], ['content']);
        $survey_a = $this->createItem(ChangeSatisfaction::class, [
            'changes_id' => $change_a->getID(),
            'type' => CommonITILSatisfaction::TYPE_INTERNAL,
            'date_begin' => $_SESSION['glpi_currenttime'],
            'satisfaction' => 4,
            'comment' => 'change comment A',
        ]);
        $survey_b = $this->createItem(ChangeSatisfaction::class, [
            'changes_id' => $change_b->getID(),
            'type' => CommonITILSatisfaction::TYPE_INTERNAL,
            'date_begin' => $_SESSION['glpi_currenttime'],
            'satisfaction' => 2,
            'comment' => 'change comment B',
        ]);

        $this->loginWeb('tech', 'tech');
        $_SESSION['glpiactiveprofile']['ticket'] = 0;
        $_SESSION['glpiactiveprofile']['change'] = CommonITILObject::READMY;
        Session::changeActiveEntities($entity_a, false);
        $_SESSION['glpigroups'] = [];

        $survey_b_item = new ChangeSatisfaction();
        $this->assertTrue($survey_b_item->getFromDBByCrit(['changes_id' => $change_b->getID()]));
        $this->assertFalse($survey_b_item->canViewItem());

        $this->graphql->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->graphql->call('query { ChangeSatisfaction { id rating comment } }', function ($call) use ($survey_a, $survey_b) {
            $call->response
                ->isOK()
                ->data('ChangeSatisfaction', function ($surveys) use ($survey_a, $survey_b) {
                    $ids = array_map('intval', array_column($surveys, 'id'));
                    $this->assertNotContains((int) $survey_a->fields['id'], $ids);
                    $this->assertNotContains((int) $survey_b->fields['id'], $ids);
                });
        });

        $_SESSION['glpiactiveprofile']['change'] = CommonITILObject::READALL;
        Session::changeActiveEntities($entity_a, false);
        $this->graphql->call('query { ChangeSatisfaction { id rating comment } }', function ($call) use ($survey_a, $survey_b) {
            $call->response
                ->isOK()
                ->data('ChangeSatisfaction', function ($surveys) use ($survey_a, $survey_b) {
                    $by_id = array_column($surveys, null, 'id');
                    $this->assertArrayHasKey((int) $survey_a->fields['id'], $by_id);
                    $this->assertArrayNotHasKey((int) $survey_b->fields['id'], $by_id);
                });
        });
    }
}
