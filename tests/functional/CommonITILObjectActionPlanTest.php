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

use CommonITILObject;
use Glpi\Tests\DbTestCase;
use ITILFollowup;
use Planning;
use Symfony\Component\DomCrawler\Crawler;
use Ticket;
use TicketTask;

use function Safe\json_encode;
use function Safe\ob_get_clean;
use function Safe\ob_start;
use function Safe\preg_replace;

class CommonITILObjectActionPlanTest extends DbTestCase
{
    private function renderTicket(Ticket $ticket): Crawler
    {
        ob_start();
        $ticket->showForm($ticket->getID());
        return new Crawler(ob_get_clean());
    }

    /**
     * @return array{0: Ticket, 1: array<string, TicketTask>}
     */
    private function createTicketWithTasks(): array
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Action plan',
            'content'     => 'Action plan description',
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'A followup',
        ]);

        $tasks = [];
        $tasks['done'] = $this->createItem(TicketTask::class, [
            'tickets_id' => $ticket->getID(),
            'content'    => 'Done task',
            'state'      => Planning::DONE,
            'actiontime' => 1800,
        ]);
        $tasks['todo'] = $this->createItem(TicketTask::class, [
            'tickets_id' => $ticket->getID(),
            'content'    => 'Unplanned task',
            'state'      => Planning::TODO,
        ]);
        $tasks['info'] = $this->createItem(TicketTask::class, [
            'tickets_id' => $ticket->getID(),
            'content'    => 'Information task',
            'state'      => Planning::INFO,
            'actiontime' => 900,
        ]);
        $tasks['planned_later'] = $this->createItem(TicketTask::class, [
            'tickets_id' => $ticket->getID(),
            'content'    => 'Task planned later',
            'state'      => Planning::TODO,
            'plan'       => [
                'begin' => '2030-01-02 10:00:00',
                'end'   => '2030-01-02 11:00:00',
            ],
        ], skip_fields: ['plan']);
        $tasks['planned_first'] = $this->createItem(TicketTask::class, [
            'tickets_id' => $ticket->getID(),
            'content'    => 'Task planned first',
            'state'      => Planning::TODO,
            'plan'       => [
                'begin' => '2030-01-01 10:00:00',
                'end'   => '2030-01-01 11:00:00',
            ],
        ], skip_fields: ['plan']);

        return [$ticket, $tasks];
    }

    public function testTasksAreDisplayedInTheActionPlan(): void
    {
        [$ticket, $tasks] = $this->createTicketWithTasks();

        $crawler = $this->renderTicket($ticket);

        // No task between the other entries of the timeline
        $this->assertCount(0, $crawler->filter('.itil-timeline > .timeline-item[data-itemtype="TicketTask"]'));
        $this->assertCount(1, $crawler->filter('.itil-timeline > .timeline-item.ITILFollowup'));

        $plan = $crawler->filter('.itil-timeline > [data-testid="action-plan"]');
        $this->assertCount(1, $plan);
        $this->assertSame('Tasks', $plan->filter('.action-plan-title')->text());

        // To do tasks first (planned ones by date), then the done ones, then the information ones
        $this->assertSame(
            [
                'TicketTask_' . $tasks['planned_first']->getID(),
                'TicketTask_' . $tasks['planned_later']->getID(),
                'TicketTask_' . $tasks['todo']->getID(),
                'TicketTask_' . $tasks['done']->getID(),
                'TicketTask_' . $tasks['info']->getID(),
            ],
            $plan->filter('.action-plan-task')->each(static fn(Crawler $task) => $task->attr('id'))
        );

        // Only the to do and done tasks have a checkbox and are counted
        $this->assertCount(4, $plan->filter('.task-state-checkbox'));
        $this->assertCount(1, $plan->filter('.task-state-checkbox[checked]'));
        $this->assertCount(0, $plan->filter('#TicketTask_' . $tasks['info']->getID() . ' .task-state-checkbox'));
        $this->assertSame('1/4', preg_replace('/\s+/', '', $plan->filter('[data-testid="action-plan-count"]')->text()));
        $this->assertSame('25', $plan->filter('.action-plan-progress .progress-bar')->attr('aria-valuenow'));

        // Count of the tasks still to do
        $this->assertSame('3', $plan->filter('.action-plan-remaining-count')->text());

        // Expanded by default, but the done tasks
        $this->assertStringContainsString('show', (string) $plan->filter('#itil-action-plan-tasks')->attr('class'));
        $this->assertSame(
            ['TicketTask_' . $tasks['done']->getID()],
            $plan->filter('.action-plan-task.action-plan-task-collapsed')->each(static fn(Crawler $task) => $task->attr('id'))
        );

        // The other entries have their own title
        $this->assertSame('Activity', $crawler->filter('.itil-timeline > [data-testid="timeline-activity-title"]')->text());

        // Banner leading back to the tasks, with their progress
        $banner = $crawler->filter('.itil-timeline [data-testid="action-plan-banner"]');
        $this->assertCount(1, $banner);
        $this->assertSame('1/4', preg_replace('/\s+/', '', $banner->filter('[data-testid="action-plan-count"]')->text()));
        $this->assertStringContainsString('Back to top', $banner->text());
    }

    public function testActionPlanIsBelowTheDescriptionWhateverTheTimelineOrder(): void
    {
        [$ticket] = $this->createTicketWithTasks();

        foreach ([CommonITILObject::TIMELINE_ORDER_NATURAL, CommonITILObject::TIMELINE_ORDER_REVERSE] as $order) {
            $_SESSION['glpitimeline_order'] = $order;

            $entries = $this->renderTicket($ticket)->filter('.itil-timeline > .timeline-item');
            $this->assertSame('timeline-ITILContent', $entries->eq(0)->attr('data-testid'), $order);
            $this->assertSame('action-plan', $entries->eq(1)->attr('data-testid'), $order);
        }
    }

    public function testActionPlanCollapsedStateIsKept(): void
    {
        [$ticket] = $this->createTicketWithTasks();

        $_SESSION['glpiitil_layout'] = json_encode(['action_plan_collapsed' => 'true']);

        $plan = $this->renderTicket($ticket)->filter('[data-testid="action-plan"]');
        $this->assertStringNotContainsString('show', (string) $plan->filter('#itil-action-plan-tasks')->attr('class'));
        $this->assertSame('false', $plan->filter('.action-plan-toggle')->attr('aria-expanded'));
    }

    public function testNoActionPlanWithoutTask(): void
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'No action plan',
            'content'     => 'No task',
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);

        $crawler = $this->renderTicket($ticket);
        $this->assertCount(0, $crawler->filter('[data-testid="action-plan"]'));
        $this->assertCount(0, $crawler->filter('[data-testid="action-plan-banner"]'));
    }
}
