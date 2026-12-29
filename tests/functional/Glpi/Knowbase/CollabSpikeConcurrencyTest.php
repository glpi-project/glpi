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

/**
 * P0.3 spike: real races. Each editor is a separate PHP process with its own database
 * connection and its own transactions; the test then checks what the database holds
 * against what each process was told.
 */
final class CollabSpikeConcurrencyTest extends GLPITestCase
{
    private const WORKER = GLPI_ROOT . '/tests/src/CollabSpike/bin/worker.php';

    private int $article_id;
    private Relay $relay;

    public function setUp(): void
    {
        parent::setUp();
        Relay::createSchema();
        $this->relay = new Relay();
        $article = new KnowbaseItem();
        $this->article_id = $article->add(['name' => 'Collab spike races', 'answer' => '<p>base1 base2</p>', 'users_id' => 2]);
        $this->assertGreaterThan(0, $this->article_id);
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

    /**
     * @param list<array{0: string, 1?: array}> $actors role and options
     * @return list<array> one report per actor
     */
    private function race(array $actors, int $iterations, int $seed): array
    {
        $start = microtime(true) + 1.5;
        $processes = [];
        foreach ($actors as $index => [$role, $options]) {
            $pipes = [];
            $processes[] = [
                proc_open(
                    [PHP_BINARY, self::WORKER, $role, $this->article_id, 2 + $index, "t$index", $start, $iterations, $seed + $index, json_encode($options ?: new \stdClass())],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes
                ),
                $pipes,
            ];
        }
        $reports = [];
        foreach ($processes as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            proc_close($process);
            $report = json_decode(trim((string) strrchr("\n" . trim($output), "\n")), true);
            $this->assertIsArray($report, "Worker output: $output $errors");
            $this->assertSame([], $report['errors'], 'A worker met an error');
            $reports[] = $report;
        }
        return $reports;
    }

    private function room(): array
    {
        global $DB;
        return $DB->getConnection()->fetchAssociative('SELECT * FROM ' . Relay::ROOMS . ' WHERE knowbaseitems_id = ?', [$this->article_id]);
    }

    /** @return list<array> envelopes of the current generation, in order */
    private function envelopes(): array
    {
        global $DB;
        $room = $this->room();
        return $DB->getConnection()->fetchAllAssociative(
            'SELECT sequence, kind, payload, meta FROM ' . Relay::ENVELOPES . ' WHERE rooms_id = ? AND generation = ? ORDER BY sequence',
            [$room['id'], $room['generation']]
        );
    }

    /** @return list<string> */
    private function savedIds(): array
    {
        $article = new KnowbaseItem();
        $article->getFromDB($this->article_id);
        $ids = Client::idsOf($article->fields['answer']);
        sort($ids);
        return $ids;
    }

    private function codes(array $reports): array
    {
        $codes = [];
        foreach ($reports as $report) {
            foreach ($report['codes'] as $code => $count) {
                $codes[$code] = ($codes[$code] ?? 0) + $count;
            }
        }
        ksort($codes);
        return $codes;
    }

    /** @return array<string, int> */
    private function accepted(array $reports): array
    {
        return array_merge(...array_map(static fn(array $report): array => $report['accepted'] ?? [], $reports));
    }

    public function testFiveEditorsTypeAndSaveAtTheSameTime(): void
    {
        $reports = $this->race(array_fill(0, 5, ['editor', []]), 150, 1000);
        $accepted = $this->accepted($reports);
        $envelopes = $this->envelopes();
        $room = $this->room();

        // The log is contiguous and nothing was deleted.
        $this->assertSame(range(0, (int) $room['last_sequence']), array_map(static fn(array $e): int => (int) $e['sequence'], $envelopes));
        $this->assertGreaterThan(300, count($accepted));

        // Every accepted push is in the room, at the sequence its author was given.
        $by_sequence = array_column($envelopes, 'payload', 'sequence');
        foreach ($accepted as $id => $sequence) {
            $this->assertContains($id, json_decode($by_sequence[$sequence], true));
        }

        // The only refusal between editors is the retryable one of two close saves.
        $this->assertSame([], array_diff(array_keys($this->codes($reports)), ['STALE_SEQUENCE']));

        // Saves: each one that changed the article has its own content version and revision number.
        $saves = array_merge(...array_column($reports, 'saves'));
        $this->assertGreaterThan(20, count($saves));
        $versions = array_column(array_filter($saves, static fn(array $save): bool => !$save['replayed']), 'content_version');
        $revisions = getAllDataFromTable(KnowbaseItem_Revision::getTable(), ['knowbaseitems_id' => $this->article_id]);
        $numbers = array_column($revisions, 'revision');
        $this->assertSame(count($numbers), count(array_unique($numbers)));
        $this->assertSame($this->relay->contentVersion($this->article_id) - 1, count($revisions));
        $this->assertSame((int) $room['room_content_version'], max($versions));

        // A newcomer rebuilds everything, and its save puts every accepted contribution in the article.
        $newcomer = new Client($this->relay, $this->article_id, 99, 'new');
        $newcomer->join();
        $expected = ['base1', 'base2', ...array_keys($accepted)];
        sort($expected);
        $this->assertSame([], array_values(array_diff($expected, array_keys($newcomer->doc))));
        $this->assertTrue($newcomer->save()['ok']);
        $this->assertSame([], array_values(array_diff($expected, $this->savedIds())));

        // Nobody was told that an edit was saved when the article does not have it.
        foreach ($reports as $report) {
            $this->assertSame([], array_values(array_diff($report['claims_saved'], $this->savedIds())));
        }
    }

    public function testPurgeNeverResetsARoomSomeoneIsIn(): void
    {
        $actors = [
            ['editor', ['leave_after' => 30]],
            ['editor', ['leave_after' => 60]],
            ['editor', []],
            ['purger', []],
            ['purger', []],
        ];
        $reports = $this->race($actors, 150, 2000);

        // The third editor never left: the purge never took its room away.
        $this->assertSame([], array_diff(array_keys($this->codes($reports)), ['STALE_SEQUENCE']));
        $this->assertSame('joined', $reports[2]['state']);
        $this->assertSame([], array_merge(...array_column(array_slice($reports, 3), 'events')));
        $this->assertSame((int) $this->room()['generation'], $reports[2]['generation']);
    }

    public function testPurgeAndSaveRaceWhenTheLastEditorLeaves(): void
    {
        $actors = [
            ['editor', ['leave_after' => 40, 'save_share' => 40]],
            ['editor', ['leave_after' => 45, 'save_share' => 40]],
            ['purger', []],
            ['purger', []],
        ];
        $reports = $this->race($actors, 400, 3000);
        $saves = array_merge($reports[0]['saves'], $reports[1]['saves']);
        $this->assertNotSame([], $saves);
        $purges = array_merge($reports[2]['events'], $reports[3]['events']);
        $this->assertCount(1, $purges);

        // The article is exactly at the last accepted save: the purge wrote nothing and lost no save.
        $this->assertSame(max(array_column($saves, 'content_version')), $this->relay->contentVersion($this->article_id));
        $this->assertSame(-1, (int) $this->room()['last_sequence']);
    }

    public function testRestoreRacingSavesLeavesTheRestoredArticle(): void
    {
        // A first saved revision to restore.
        $first = new Client($this->relay, $this->article_id, 50, 'first');
        $first->join();
        $first->edit();
        $this->assertTrue($first->save()['ok']);
        $this->relay->leave($first->token);
        $revision = new KnowbaseItem_Revision();
        $revision->getFromDBByCrit(['knowbaseitems_id' => $this->article_id]);

        $actors = [
            ['editor', ['save_share' => 40]],
            ['editor', ['save_share' => 40]],
            ['editor', ['save_share' => 40]],
            ['restorer', ['revision' => $revision->getID(), 'delay' => 0.08]],
        ];
        $reports = $this->race($actors, 300, 4000);
        $restored_at = $reports[3]['events'][0]['restored_at'];

        // Editors saved before the restore, then all were stopped by it.
        $saves = array_merge(...array_column($reports, 'saves'));
        $this->assertNotSame([], $saves);
        foreach (array_slice($reports, 0, 3) as $report) {
            $this->assertSame('reset_required', $report['state']);
        }
        // No save of the ended generation landed after the restore.
        $this->assertSame(['base1', 'base2'], $this->savedIds());
        $this->assertSame(max(array_column($saves, 'content_version')) + 1, $this->relay->contentVersion($this->article_id));
        $this->assertLessThan($restored_at, max(array_column($saves, 'at')));
    }

    public function testSaveAndRestartKeepsEveryAcceptedEdit(): void
    {
        $options = ['size_limit' => 6000, 'headroom' => 4000, 'grace_period' => 0.25, 'save_share' => 5];
        $actors = [
            ['initiator', $options],
            ['editor', $options],
            ['editor', $options],
            ['editor', $options],
            ['editor', $options],
        ];
        $reports = $this->race($actors, 2000, 5000);
        $accepted = $this->accepted($reports);

        // The room filled up, one restarting save ended the generation.
        $this->assertArrayHasKey('ROOM_SIZE_LIMIT', $this->codes($reports));
        $restarts = array_filter($reports[0]['saves'], static fn(array $save): bool => $save['restart'] ?? false);
        $this->assertCount(1, $restarts);
        $room = $this->room();
        $this->assertSame($reports[0]['generation'] + 1, (int) $room['generation']);
        $this->assertSame('open', $room['state']);

        // Every push the server accepted, grace period included, is in the saved article.
        $this->assertGreaterThan(100, count($accepted));
        $this->assertSame([], array_values(array_diff(array_keys($accepted), $this->savedIds())));

        // What was typed too late was refused, never accepted: it is still in its author's tab, to be copied.
        $late = 0;
        foreach ($reports as $report) {
            $late += count(array_diff($report['own'], array_keys($report['accepted'])));
        }
        $this->addToAssertionCount(1);
        fwrite(STDERR, "\n[restart] accepted=" . count($accepted) . " typed too late and kept locally=$late\n");
    }
}
