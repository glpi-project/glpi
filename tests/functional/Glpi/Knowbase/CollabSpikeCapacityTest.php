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

namespace tests\units\Glpi\Knowbase;

use Glpi\Tests\CollabSpike\Client;
use Glpi\Tests\CollabSpike\Relay;
use Glpi\Tests\GLPITestCase;
use KnowbaseItem;
use KnowbaseItem_Revision;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * P0.3 spike, capacity: cost in the database of a room that holds a long session.
 * Row counts and sizes come from CollabSpikeCapacity.spec.js. Timings are printed, not asserted.
 */
final class CollabSpikeCapacityTest extends GLPITestCase
{
    private int $article_id;

    public function setUp(): void
    {
        parent::setUp();
        Relay::createSchema();
        $article = new KnowbaseItem();
        $this->article_id = $article->add(['name' => 'Collab spike capacity', 'answer' => '<p>base1</p>', 'users_id' => 2]);
    }

    public function tearDown(): void
    {
        global $DB;
        $DB->delete(KnowbaseItem_Revision::getTable(), ['knowbaseitems_id' => $this->article_id]);
        $DB->delete(KnowbaseItem::getTable(), ['id' => $this->article_id]);
        $DB->delete('glpi_logs', ['itemtype' => KnowbaseItem::class, 'items_id' => $this->article_id]);
        Relay::dropSchema();
        parent::tearDown();
    }

    public static function rooms(): iterable
    {
        yield '10 000 rows' => [10_000, 40];
        yield '50 000 rows' => [50_000, 40];
        yield '200 000 rows' => [200_000, 40];
    }

    #[DataProvider('rooms')]
    public function testCostOfALongRoom(int $rows, int $push_bytes): void
    {
        global $DB;
        $relay = new Relay();
        $relay->size_limit = PHP_INT_MAX;
        $client = new Client($relay, $this->article_id, 2, 'a');
        $client->join();
        $payload = str_repeat('x', $push_bytes);

        $push_times = [];
        for ($i = 0; $i < $rows; $i++) {
            $start = hrtime(true);
            $relay->push($client->token, $payload);
            if ($i % 50 === 0) {
                $push_times[] = (hrtime(true) - $start) / 1e6;
            }
        }
        sort($push_times);

        $time = static function (callable $callable): array {
            $start = hrtime(true);
            $result = $callable();
            return [round((hrtime(true) - $start) / 1e6, 1), $result];
        };
        [$join_ms, $everything] = $time(fn() => $relay->pull($client->token, -1));
        [$pull_ms] = $time(fn() => $relay->pull($client->token, $rows - 5));
        [$idle_pull_ms] = $time(fn() => $relay->pull($client->token, $rows));
        $client->acked = $rows;
        $client->base_content_version = $relay->contentVersion($this->article_id);
        $client->doc = ['base1' => true, 'saved' => true];
        [$save_ms, $save] = $time(fn() => $client->saveOnce());
        $this->assertTrue($save['ok']);

        $DB->getConnection()->executeStatement('ANALYZE TABLE ' . Relay::ENVELOPES);
        $size = $DB->getConnection()->fetchAssociative(
            'SELECT data_length + index_length AS bytes FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [Relay::ENVELOPES]
        );

        [$reset_ms] = $time(fn() => $relay->reset($this->article_id));

        fwrite(STDERR, "\nDBCAPACITY " . json_encode([
            'rows' => $rows,
            'push_ms_median' => round($push_times[(int) (count($push_times) / 2)], 2),
            'push_ms_p95' => round($push_times[(int) (count($push_times) * 0.95)], 2),
            'join_pull_ms' => $join_ms,
            'join_pull_kb' => (int) round(array_sum(array_map(static fn(array $e): int => strlen($e['payload']), $everything['envelopes'])) / 1024),
            'pull_of_5_ms' => $pull_ms,
            'empty_pull_ms' => $idle_pull_ms,
            'save_ms' => $save_ms,
            'reset_ms' => $reset_ms,
            'table_mb_before_reset' => round((int) $size['bytes'] / 1048576, 1),
        ]) . "\n");
    }
}
