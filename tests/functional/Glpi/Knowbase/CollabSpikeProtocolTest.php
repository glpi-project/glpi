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
use Glpi\Tests\CollabSpike\InjectedFailure;
use Glpi\Tests\CollabSpike\Relay;
use Glpi\Tests\DbTestCase;
use KnowbaseItem;
use KnowbaseItem_Revision;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * P0.3 spike: every protocol case of ADR 0001 and ADR 0003, one request at a time.
 * Real races between connections are in CollabSpikeConcurrencyTest.
 */
final class CollabSpikeProtocolTest extends DbTestCase
{
    private Relay $relay;
    private int $article_id;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        Relay::createSchema();
    }

    public static function tearDownAfterClass(): void
    {
        Relay::dropSchema();
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->login();
        $this->relay = new Relay();
        $this->article_id = $this->createItem(KnowbaseItem::class, [
            'name' => 'Collab spike',
            'answer' => '<p>base1 base2</p>',
        ], ['answer'])->getID();
    }

    private function client(int $user, string $tab = 'a'): Client
    {
        $client = new Client($this->relay, $this->article_id, $user, $tab);
        $client->join();
        return $client;
    }

    private function article(): array
    {
        $article = new KnowbaseItem();
        $article->getFromDB($this->article_id);
        return $article->fields;
    }

    /** @return list<string> */
    private function savedIds(): array
    {
        return Client::idsOf($this->article()['answer']);
    }

    private function room(): array
    {
        global $DB;
        return $DB->getConnection()->fetchAssociative(
            'SELECT * FROM ' . Relay::ROOMS . ' WHERE knowbaseitems_id = ?',
            [$this->article_id]
        );
    }

    private function envelopeCount(): int
    {
        global $DB;
        return (int) $DB->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ' . Relay::ENVELOPES . ' e JOIN ' . Relay::ROOMS
            . ' r ON r.id = e.rooms_id AND r.generation = e.generation WHERE r.knowbaseitems_id = ?',
            [$this->article_id]
        );
    }

    private function revisionCount(): int
    {
        return countElementsInTable(KnowbaseItem_Revision::getTable(), ['knowbaseitems_id' => $this->article_id]);
    }

    /** Everything a failed or refused save must leave untouched. */
    private function snapshot(): array
    {
        $article = $this->article();
        return [
            'answer' => $article['answer'],
            'name' => $article['name'],
            'illustration' => $article['illustration'],
            'revisions' => $this->revisionCount(),
            'content_version' => $this->relay->contentVersion($this->article_id),
            'room' => $this->room(),
            'envelopes' => $this->envelopeCount(),
        ];
    }

    private function assertSameIds(array $expected, array $actual): void
    {
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual);
    }

    public function testSeedRaceHasOneWinner(): void
    {
        $a = $this->relay->join($this->article_id, 2, 'a');
        $b = $this->relay->join($this->article_id, 3, 'a');
        $this->assertSame(-1, $a['last_sequence']);
        $version = $this->relay->contentVersion($this->article_id);

        $this->assertSame('SEED_REQUIRED', $this->relay->push($a['token'], '["x"]')['code']);
        $this->assertSame(0, $this->relay->seed($a['token'], $version, '["base1","base2"]')['sequence']);
        $this->assertSame('STALE_SEQUENCE', $this->relay->seed($b['token'], $version, '["base1","base2"]')['code']);
        // D60: a taken seed wins over a version mismatch.
        $this->assertSame('STALE_SEQUENCE', $this->relay->seed($b['token'], $version + 7, '[]')['code']);
        $this->assertSame(1, $this->envelopeCount());
    }

    public function testSeedOnStaleVersionIsRefused(): void
    {
        $a = $this->relay->join($this->article_id, 2, 'a');
        $stale = $this->relay->contentVersion($this->article_id) - 1;

        $this->assertSame('STALE_CONTENT', $this->relay->seed($a['token'], $stale, '[]')['code']);
        $this->assertSame(0, $this->envelopeCount());
    }

    public function testSaveInEmptyGenerationIsRefused(): void
    {
        $a = new Client($this->relay, $this->article_id, 2, 'a');
        $a->token = $this->relay->join($this->article_id, 2, 'a')['token'];
        $a->loadForm();

        $this->assertSame('SEED_REQUIRED', $a->saveOnce()['code']);
    }

    public static function sequenceCases(): iterable
    {
        yield 'B = last_sequence, no pending' => [false, false];
        yield 'B = last_sequence, pending' => [false, true];
        yield 'B < last_sequence, no pending' => [true, false];
        yield 'B < last_sequence, pending' => [true, true];
    }

    #[DataProvider('sequenceCases')]
    public function testSaveStoresTheSaverDocumentAndDeletesNothing(bool $other_pushes_after, bool $with_pending): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $pushed = $a->edit();
        $a->push();
        $a->pull();
        $late = null;
        if ($other_pushes_after) {
            $late = $b->edit();
            $b->push();
        }
        $pending = $with_pending ? $a->edit() : null;
        $before = $this->envelopeCount();

        $answer = $a->saveOnce();

        $this->assertTrue($answer['ok']);
        $this->assertSame($a->acked, $answer['saved_through']);
        $this->assertSameIds(array_filter(['base1', 'base2', $pushed, $pending]), $this->savedIds());
        // Nothing deleted: the pending update, then the control, are appended.
        $this->assertSame($before + ($with_pending ? 2 : 1), $this->envelopeCount());
        $this->assertSame($answer['sequence'], (int) $this->room()['last_save_sequence']);
        $this->assertSame($answer['content_version'], (int) $this->room()['room_content_version']);
        $this->assertSame([], $a->unsaved());

        // Everyone converges, and B's later edit is still in the room and still unsaved for B.
        $a->pull();
        $b->pull();
        $this->assertSameIds(array_keys($a->doc), array_keys($b->doc));
        $this->assertSame($answer['content_version'], $b->base_content_version);
        $this->assertSame($late === null ? [] : [$late], $b->unsaved());
    }

    public function testSaveWithSequenceOutOfRangeIsRefused(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $a->edit();
        $a->push();
        $a->pull();
        $this->assertTrue($a->saveOnce()['ok']);
        $before = $this->snapshot();

        // B never pulled the save: its B is below last_save_sequence.
        $this->assertSame('STALE_SEQUENCE', $b->saveOnce()['code']);
        $this->assertSame('STALE_SEQUENCE', $b->saveOnce(['b' => -1])['code']);
        $this->assertSame('STALE_SEQUENCE', $b->saveOnce(['b' => 999])['code']);
        $this->assertEquals($before, $this->snapshot());
    }

    public function testSaveOnAnotherContentVersionIsRefusedWithoutRetry(): void
    {
        $a = $this->client(2);
        $before = $this->snapshot();

        $answer = $a->saveOnce(['base_content_version' => $a->base_content_version + 1]);

        $this->assertSame('STALE_CONTENT', $answer['code']);
        $this->assertFalse($answer['retry']);
        $this->assertEquals($before, $this->snapshot());
    }

    public function testPushesNeverRefuseASave(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $request = $a->capture();
        $late = [];
        for ($i = 0; $i < 20; $i++) {
            $late[] = $b->edit();
            $b->push();
        }

        $answer = $a->send($request);

        $this->assertTrue($answer['ok']);
        $b->pull();
        $this->assertSameIds($late, $b->unsaved());
        // The next saver who integrated them covers them.
        $this->assertTrue($b->saveOnce()['ok']);
        $this->assertSameIds(['base1', 'base2', ...$late], $this->savedIds());
        $this->assertSame([], $b->unsaved());
    }

    public function testTwoSavesAtTheSameSequence(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $from_a = $a->edit();
        $from_b = $b->edit();
        $request_a = $a->capture();
        $request_b = $b->capture();

        $this->assertTrue($a->send($request_a)['ok']);
        $second = $b->send($request_b);
        $this->assertSame('STALE_SEQUENCE', $second['code']);
        $this->assertTrue($second['retry']);

        // B catches up, captures again and includes A's content.
        $this->assertTrue($b->save()['ok']);
        $this->assertSameIds(['base1', 'base2', $from_a, $from_b], $this->savedIds());
    }

    public function testASaveAfterACollaboratorSaveIsNotStale(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $a->edit();
        $this->assertTrue($a->saveOnce()['ok']);

        $b->pull();
        $b->edit();
        $answer = $b->saveOnce();

        $this->assertTrue($answer['ok']);
    }

    public function testASaveIsReplayedOnlyForTheSameRequest(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $a->edit();
        $request = $a->capture();
        $first = $a->send($request);
        $before = $this->snapshot();

        $replay = $a->send($request);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['content_version'], $replay['content_version']);
        $this->assertSame($first['sequence'], $replay['sequence']);
        $this->assertEquals($before, $this->snapshot());

        // Still recognized after a later save by someone else.
        $b->pull();
        $b->edit();
        $this->assertTrue($b->saveOnce()['ok']);
        $before = $this->snapshot();
        $this->assertTrue($a->send($request)['replayed']);
        $this->assertEquals($before, $this->snapshot());

        $this->assertSame('IDEMPOTENCY_CONFLICT', $a->send(['html' => '<p>other</p>'] + $request)['code']);
        // The key belongs to its tab: another tab using it is an ordinary save, here a stale one.
        $this->assertSame('STALE_SEQUENCE', $b->send(['b' => 0] + $request)['code']);
    }

    public function testASaverThatDisappearsLeavesItsUnpushedEditsInTheRoom(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $never_pushed = $a->edit();

        $this->assertTrue($a->saveOnce()['ok']);
        // A is gone. B and a newcomer get A's edit from the room.
        $b->pull();
        $c = $this->client(4);

        $this->assertArrayHasKey($never_pushed, $b->doc);
        $this->assertSameIds($this->savedIds(), array_keys($c->doc));
    }

    public function testAFaultySaverCannotRemoveAnythingFromTheRoom(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $from_b = $b->edit();
        $b->push();
        $a->pull();
        $before = $this->envelopeCount();

        // A claims to have integrated everything but sends an article without B's work.
        $this->assertTrue($a->saveOnce(['html' => '<p>base1</p>'])['ok']);
        $this->assertSameIds(['base1'], $this->savedIds());
        $this->assertSame($before + 1, $this->envelopeCount());

        // B is told its edit is saved, which is false: this is the stated limit of the design.
        $b->pull();
        $this->assertSame([], $b->unsaved());
        // The room still holds everything: any editor's save repairs the article.
        $this->assertTrue($b->saveOnce()['ok']);
        $this->assertSameIds(['base1', 'base2', $from_b], $this->savedIds());
    }

    public function testADuplicatePushChangesNothingInTheDocument(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $id = $a->edit();
        $payload = Client::encode([$id]);

        $first = $this->relay->push($a->token, $payload);
        $second = $this->relay->push($a->token, $payload);
        $b->pull();

        $this->assertSame($first['sequence'] + 1, $second['sequence']);
        $this->assertSameIds(['base1', 'base2', $id], array_keys($b->doc));
    }

    public function testAnUntouchedFormFieldIsRebasedAutomatically(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $this->assertTrue($b->saveOnce(['name' => 'Title by B'])['ok']);
        $a->pull();
        $a->edit();

        $stale = $a->saveOnce();
        $this->assertSame('STALE_FORM', $stale['code']);
        $this->assertSame('Title by B', $stale['current']['name']);

        $this->assertTrue($a->save()['ok']);
        $this->assertSame('Title by B', $this->article()['name']);
    }

    public function testASameFieldConflictIsResolvedEitherWay(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $this->assertTrue($b->saveOnce(['name' => 'Title by B'])['ok']);
        $a->pull();
        $a->name = 'Title by A';
        $before = $this->snapshot();

        $stale = $a->saveOnce();
        $this->assertSame('STALE_FORM', $stale['code']);
        $this->assertEquals($before, $this->snapshot());

        // A second form change lands while A resolves the conflict.
        $b->pull();
        $this->assertTrue($b->saveOnce(['name' => 'Title by B, again'])['ok']);
        $a->pull();
        $a->form_version = Relay::formVersion($stale['current']['name'], $stale['current']['illustration']);
        $again = $a->saveOnce();
        $this->assertSame('STALE_FORM', $again['code']);
        $this->assertSame('Title by B, again', $again['current']['name']);

        // "Keep mine".
        $a->form_version = Relay::formVersion($again['current']['name'], $again['current']['illustration']);
        $this->assertTrue($a->saveOnce()['ok']);
        $this->assertSame('Title by A', $this->article()['name']);

        // "Take theirs", from B's side.
        $b->pull();
        $b->name = 'Lost title';
        $theirs = $b->saveOnce();
        $this->assertSame('STALE_FORM', $theirs['code']);
        $b->name = $theirs['current']['name'];
        $b->form_version = Relay::formVersion($b->name, $theirs['current']['illustration']);
        $this->assertTrue($b->saveOnce()['ok']);
        $this->assertSame('Title by A', $this->article()['name']);
    }

    public function testATitleOnlySaveKeepsTheContentVersion(): void
    {
        $a = $this->client(2);
        $version = $this->relay->contentVersion($this->article_id);
        $revisions = $this->revisionCount();
        $envelopes = $this->envelopeCount();

        $answer = $a->saveOnce(['name' => 'Only the title']);

        $this->assertTrue($answer['ok']);
        $this->assertSame($version, $answer['content_version']);
        $this->assertSame('Only the title', $this->article()['name']);
        $this->assertSame($revisions, $this->revisionCount());
        $this->assertSame($envelopes + 1, $this->envelopeCount());
    }

    public function testASaveThatChangesNothingStillRecordsTheControl(): void
    {
        $a = $this->client(2);
        $before = $this->snapshot();

        $answer = $a->saveOnce();

        $this->assertTrue($answer['ok']);
        $this->assertSame($before['content_version'], $answer['content_version']);
        $this->assertSame($before['revisions'], $this->revisionCount());
        $this->assertSame($before['answer'], $this->article()['answer']);
        $this->assertSame($before['envelopes'] + 1, $this->envelopeCount());
    }

    public function testTheIllustrationIsSavedWithTheForm(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);

        $this->assertTrue($a->saveOnce(['illustration' => 'browse-kb'])['ok']);
        $this->assertSame('browse-kb', $this->article()['illustration']);
        $b->pull();
        $this->assertSame('STALE_FORM', $b->saveOnce()['code']);
    }

    public function testTheSanitizerOutputIsStoredAndIsStable(): void
    {
        $a = $this->client(2);
        $html = '<p>base1 x=1</p><script>alert(1)</script><p onclick="x()">base2</p>';

        $first = $a->saveOnce(['html' => $html]);
        $this->assertTrue($first['ok']);
        $this->assertSame('<p>base1 x&#61;1</p><p>base2</p>', $this->article()['answer']);

        // The same HTML again: the stored form is unchanged, so is the content version.
        $a->pull();
        $second = $a->saveOnce(['html' => $html]);
        $this->assertSame($first['content_version'], $second['content_version']);
    }

    public function testTheSaverIsRecordedAsAuthor(): void
    {
        $creator = (int) $this->article()['users_id'];
        $saver = getItemByTypeName('User', 'tech', true);
        $this->assertNotSame($creator, $saver);
        $a = $this->client($saver);
        $a->edit();

        $this->assertTrue($a->saveOnce()['ok']);

        // GLPI's own save never changes the author: the relay has to set it.
        $revision = new KnowbaseItem_Revision();
        $revision->getFromDBByCrit(['knowbaseitems_id' => $this->article_id]);
        $this->assertSame($saver, (int) $this->article()['users_id']);
        $this->assertSame($creator, (int) $revision->fields['users_id']);
    }

    public static function writes(): iterable
    {
        yield 'after the article write' => ['article'];
        yield 'after the content version write' => ['version'];
        yield 'after the pending update write' => ['pending'];
        yield 'after the control write' => ['control'];
    }

    #[DataProvider('writes')]
    public function testAFailureAfterAnyWriteRollsEverythingBack(string $write): void
    {
        $a = $this->client(2);
        $a->edit();
        $before = $this->snapshot();
        $this->relay->fail_after = $write;

        try {
            $a->saveOnce(['name' => 'New title']);
            $this->fail('The injected failure did not happen');
        } catch (InjectedFailure) {
            $this->assertEquals($before, $this->snapshot());
        }

        // The same capture succeeds once the failure is gone.
        $this->relay->fail_after = null;
        $this->assertTrue($a->saveOnce(['name' => 'New title'])['ok']);
    }

    public function testPurgeResetsOnlyAnEmptyRoom(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $a->edit();
        $a->push();
        $generation = (int) $this->room()['generation'];

        $this->assertFalse($this->relay->purge($this->article_id));
        $this->relay->leave($a->token);
        $this->assertFalse($this->relay->purge($this->article_id));
        $this->relay->leave($b->token);
        $this->assertTrue($this->relay->purge($this->article_id));

        $room = $this->room();
        $this->assertSame($generation + 1, (int) $room['generation']);
        $this->assertSame(-1, (int) $room['last_sequence']);
        $this->assertSame(0, $this->envelopeCount());
    }

    public function testEveryRequestOfAnEndedGenerationIsRefused(): void
    {
        $a = $this->client(2);
        $unsent = $a->edit();
        $this->relay->reset($this->article_id);
        $before = $this->snapshot();

        $this->assertSame('GENERATION_CHANGED', $a->push()['code']);
        $this->assertSame('GENERATION_CHANGED', $a->pull()['code']);
        $this->assertSame('GENERATION_CHANGED', $a->saveOnce()['code']);
        $this->assertSame('GENERATION_CHANGED', $this->relay->seed($a->token, 1, '[]')['code']);
        $this->assertSame('GENERATION_CHANGED', $this->relay->restart($a->token)['code']);
        $this->assertEquals($before, $this->snapshot());
        $this->assertSame('reset_required', $a->state);
        // The text is still in the tab, to be copied.
        $this->assertArrayHasKey($unsent, $a->doc);
    }

    public function testRestoreSavesTheRevisionAndResetsTheRoom(): void
    {
        $a = $this->client(2);
        $a->edit();
        $this->assertTrue($a->saveOnce()['ok']);
        $revision = new KnowbaseItem_Revision();
        $revision->getFromDBByCrit(['knowbaseitems_id' => $this->article_id]);
        $generation = (int) $this->room()['generation'];
        $version = $this->relay->contentVersion($this->article_id);

        $this->relay->restore($this->article_id, $revision->getID(), 2);

        $this->assertSameIds(['base1', 'base2'], $this->savedIds());
        $this->assertSame($generation + 1, (int) $this->room()['generation']);
        $this->assertSame($version + 1, $this->relay->contentVersion($this->article_id));
        $a->edit();
        $this->assertSame('GENERATION_CHANGED', $a->saveOnce()['code']);
        $this->assertSameIds(['base1', 'base2'], $this->savedIds());

        // A new session starts from the restored article.
        $b = $this->client(3);
        $this->assertSameIds(['base1', 'base2'], array_keys($b->doc));
    }

    public function testASaveStartedBelowTheLimitCompletesAndASaveAtTheLimitIsRefused(): void
    {
        $a = $this->client(2);
        $this->relay->size_limit = (int) $this->room()['stored_bytes'] + 40;
        $a->edit();
        $request = $a->capture();
        $this->assertGreaterThan(0, strlen($request['p']));

        // Below the limit: the pending update and the control go into the headroom.
        $this->assertTrue($a->send($request)['ok']);
        $a->pull();

        $b = $this->client(3);
        while ($b->push()['ok']) {
            $b->edit();
        }
        $this->assertSame('ROOM_SIZE_LIMIT', $b->log[array_key_last($b->log)]['code']);
        $this->assertSame('read_only', $b->state);
        $before = $this->snapshot();

        // At the limit: an ordinary save writes nothing.
        $b->pull();
        $this->assertSame('ROOM_SIZE_LIMIT', $b->saveOnce()['code']);
        $this->assertEquals($before, $this->snapshot());
        $this->assertLessThanOrEqual($this->relay->size_limit + $this->relay->headroom, (int) $before['room']['stored_bytes']);
    }

    public function testSaveAndRestart(): void
    {
        $a = $this->client(2);
        $b = $this->client(3);
        $this->relay->grace_period = 0.2;
        $from_b = $b->edit();
        $generation = (int) $this->room()['generation'];

        $restart = $this->relay->restart($a->token);
        $this->assertTrue($restart['ok']);
        // A second Restart does not extend the grace period.
        $this->assertEqualsWithDelta($restart['grace_end'], $this->relay->restart($b->token)['grace_end'], 0.001);

        // Too early: refused, retry allowed.
        $a->pull();
        $early = $a->saveOnce(['restart' => true]);
        $this->assertSame('ROOM_RESTARTING', $early['code']);
        $this->assertTrue($early['retry']);

        // During the grace period B learns about the restart and pushes its last edits.
        $b->pull();
        $this->assertSame('restarting', $b->state);
        $this->assertTrue($b->push()['ok']);

        usleep(250_000);
        $too_late = $b->edit();
        $this->assertSame('ROOM_RESTARTING', $b->push()['code']);
        // An ordinary save is refused too while the room restarts.
        $b->pull();
        $this->assertSame('ROOM_RESTARTING', $b->saveOnce()['code']);

        // The restarting save must cover the whole room.
        $partial = $a->saveOnce(['restart' => true]);
        $this->assertSame('STALE_SEQUENCE', $partial['code']);
        $a->pull();
        $request = $a->capture(['restart' => true]);
        $answer = $a->send($request);

        $this->assertTrue($answer['ok']);
        $this->assertSameIds(['base1', 'base2', $from_b], $this->savedIds());
        $room = $this->room();
        $this->assertSame($generation + 1, (int) $room['generation']);
        $this->assertSame('open', $room['state']);
        $this->assertSame(0, $this->envelopeCount());

        // A lost response: the retry comes from the ended generation and is recognized (D33).
        $before = $this->snapshot();
        $replay = $a->send($request);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($answer['content_version'], $replay['content_version']);
        $this->assertEquals($before, $this->snapshot());
        // Anyone else is told the generation changed, and B still holds its late edit.
        $this->assertSame('GENERATION_CHANGED', $b->saveOnce(['restart' => true])['code']);
        $this->assertArrayHasKey($too_late, $b->doc);

        // The next generation starts from the saved article.
        $c = $this->client(4);
        $this->assertSameIds($this->savedIds(), array_keys($c->doc));
        $this->assertSame($answer['content_version'], $c->base_content_version);
    }

    public function testAFailedRestartLeavesTheRoomRestartingAndComplete(): void
    {
        $a = $this->client(2);
        $this->relay->grace_period = 0.0;
        $a->edit();
        $a->push();
        $this->relay->restart($a->token);
        $a->pull();
        $before = $this->snapshot();
        $this->relay->fail_after = 'reset';

        try {
            $a->saveOnce(['restart' => true]);
            $this->fail('The injected failure did not happen');
        } catch (InjectedFailure) {
            $this->assertEquals($before, $this->snapshot());
        }

        // Another editor takes over.
        $this->relay->fail_after = null;
        $b = $this->client(3);
        $this->assertTrue($b->saveOnce(['restart' => true])['ok']);
    }

    public function testARestartOnAStaleArticleIsRefused(): void
    {
        $a = $this->client(2);
        $this->relay->grace_period = 0.0;
        $this->relay->restart($a->token);
        $a->pull();
        $before = $this->snapshot();

        $this->assertSame('STALE_CONTENT', $a->saveOnce(['restart' => true, 'base_content_version' => 99])['code']);
        $this->assertSame('STALE_FORM', $a->saveOnce(['restart' => true, 'form_version' => 'old'])['code']);
        $this->assertEquals($before, $this->snapshot());
    }

    public function testRevisionNumbersAreNotProtectedByTheDatabase(): void
    {
        global $DB;
        $row = ['knowbaseitems_id' => $this->article_id, 'revision' => 1, 'language' => null];

        // The unique key includes `language`, which is NULL for an article: it never rejects anything.
        $this->assertTrue($DB->insert(KnowbaseItem_Revision::getTable(), $row));
        $this->assertTrue($DB->insert(KnowbaseItem_Revision::getTable(), $row));
        $this->assertSame(2, $this->revisionCount());
    }
}
