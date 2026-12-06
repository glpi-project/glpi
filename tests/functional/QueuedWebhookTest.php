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

use CronTask;
use Glpi\Tests\DbTestCase;
use QueuedWebhook;
use Webhook;

class QueuedWebhookTest extends DbTestCase
{
    /** @var resource|null */
    private $fake_proxy = null;

    public function testQueuedWebhookClean()
    {
        $this->login();

        // Ajouter des entrées Webhook
        $webhook1 = new Webhook();
        $webhook1->add([
            'name' => 'webhook1',
            'sent_try' => 3,
        ]);

        $webhook2 = new Webhook();
        $webhook2->add([
            'name' => 'webhook2',
            'sent_try' => 1,
        ]);

        $this->assertGreaterThan(0, $webhook1->getID());
        $this->assertGreaterThan(0, $webhook2->getID());

        $queuedWebhook1 = new QueuedWebhook();
        $queuedWebhook1->add([
            'webhooks_id' => $webhook1->getID(),
            'send_time' => date("Y-m-d H:i:s", time() - (40 * DAY_TIMESTAMP)),
        ]);

        $queuedWebhook2 = new QueuedWebhook();
        $queuedWebhook2->add([
            'webhooks_id' => $webhook1->getID(),
            'send_time' => date("Y-m-d H:i:s", time() - (35 * DAY_TIMESTAMP)),
        ]);

        $queuedWebhook3 = new QueuedWebhook();
        $queuedWebhook3->add([
            'webhooks_id' => $webhook2->getID(),
            'send_time' => date("Y-m-d H:i:s", time() + (1 * DAY_TIMESTAMP)),
        ]);

        $queuedWebhook4 = new QueuedWebhook();
        $queuedWebhook4->add([
            'webhooks_id' => $webhook2->getID(),
            'send_time' => date("Y-m-d H:i:s", time() + (3 * DAY_TIMESTAMP)),
        ]);

        $this->assertGreaterThan(0, $queuedWebhook1->getID());
        $this->assertGreaterThan(0, $queuedWebhook2->getID());
        $this->assertGreaterThan(0, $queuedWebhook3->getID());
        $this->assertGreaterThan(0, $queuedWebhook4->getID());

        $queuedWebhook1->update(
            [
                'id' => $queuedWebhook1->getID(),
                'sent_try' => 4,
            ],
        );

        $this->assertEquals(4, $queuedWebhook1->fields['sent_try']);

        $queuedWebhook2->update(
            [
                'id' => $queuedWebhook2->getID(),
                'sent_try' => 1,
            ],
        );

        $this->assertEquals(1, $queuedWebhook2->fields['sent_try']);

        $cron = new CronTask();
        $cron->getFromDBByCrit([
            'itemtype' => QueuedWebhook::class,
            'name' => 'queuedwebhookclean',
        ]);

        QueuedWebhook::cronQueuedWebhookClean($cron);

        $this->assertFalse($queuedWebhook1->getFromDB($queuedWebhook1->getID()));
        $this->assertFalse($queuedWebhook2->getFromDB($queuedWebhook2->getID()));
        $this->assertTrue($queuedWebhook3->getFromDB($queuedWebhook3->getID()));
        $this->assertTrue($queuedWebhook4->getFromDB($queuedWebhook4->getID()));
    }

    public function testErrorResponseDoesNotBlockQueue(): void
    {
        global $CFG_GLPI;

        $this->login();

        $webhook = $this->createItem(Webhook::class, [
            'name'     => 'webhook with error response',
            'sent_try' => 3,
        ]);

        $queued_ids = [];
        foreach ([1, 2] as $i) {
            $queued_ids[] = $this->createItem(QueuedWebhook::class, [
                'webhooks_id' => $webhook->getID(),
                'url'         => 'http://glpi-test.invalid/' . $i,
                'headers'     => '{}',
                'body'        => '{}',
                'http_method' => 'POST',
                'send_time'   => date('Y-m-d H:i:s', time() - (3 - $i) * HOUR_TIMESTAMP),
            ])->getID();
        }

        // All requests go to a local fake proxy that returns a 400 error.
        $CFG_GLPI['proxy_name'] = '127.0.0.2';
        $CFG_GLPI['proxy_port'] = $this->startFakeProxy();
        $CFG_GLPI['proxy_user'] = '';

        QueuedWebhook::cronQueuedWebhook();

        // Both webhooks are sent once and the error code is saved:
        // the first webhook does not block the queue.
        foreach ($queued_ids as $queued_id) {
            $queued_webhook = QueuedWebhook::getById($queued_id);
            $this->assertInstanceOf(QueuedWebhook::class, $queued_webhook);
            $this->assertSame(1, $queued_webhook->fields['sent_try']);
            $this->assertSame(400, $queued_webhook->fields['last_status_code']);
        }
    }

    public function tearDown(): void
    {
        if ($this->fake_proxy !== null) {
            proc_terminate($this->fake_proxy);
            $this->fake_proxy = null;
        }
        parent::tearDown();
    }

    /**
     * Start a fake HTTP proxy that returns a 400 error for any request.
     *
     * @return int The proxy port.
     */
    private function startFakeProxy(): int
    {
        $process = proc_open(
            [PHP_BINARY, '-r', <<<'PHP'
                $server = stream_socket_server('tcp://127.0.0.2:0');
                echo explode(':', stream_socket_get_name($server, false))[1], "\n";
                while ($conn = stream_socket_accept($server, 10)) {
                    while (($line = fgets($conn)) !== false && trim($line) !== '');
                    fwrite($conn, "HTTP/1.1 400 Bad Request\r\nContent-Length: 5\r\nConnection: close\r\n\r\nerror");
                    fclose($conn);
                }
            PHP],
            [1 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $this->fake_proxy = $process;

        return (int) fgets($pipes[1]);
    }
}
