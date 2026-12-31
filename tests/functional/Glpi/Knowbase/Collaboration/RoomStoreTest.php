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

namespace tests\unit\Glpi\Knowbase\Collaboration;

use Glpi\Knowbase\Collaboration\CollaborationException;
use Glpi\Knowbase\Collaboration\ControlType;
use Glpi\Knowbase\Collaboration\ErrorCode;
use Glpi\Knowbase\Collaboration\LockedRoom;
use Glpi\Knowbase\Collaboration\Presence;
use Glpi\Knowbase\Collaboration\Room;
use Glpi\Knowbase\Collaboration\RoomLimits;
use Glpi\Knowbase\Collaboration\RoomStore;
use Glpi\Knowbase\Collaboration\Update;
use Glpi\Tests\DbTestCase;
use InvalidArgumentException;
use KnowbaseItem;
use KnowbaseItemTranslation;
use LogicException;
use Throwable;
use User;

use function Safe\json_decode;
use function Safe\strtotime;

final class RoomStoreTest extends DbTestCase
{
    private const USER = 2;
    private const TAB = 'tab-a';
    private const FINGERPRINT = '9f86d081884c7d659a2fbd0a5d3f0b6a1e2c3d4e5f60718293a4b5c6d7e8f901';

    public function setUp(): void
    {
        parent::setUp();
        $this->login();
        $this->setCurrentTime('2030-01-01 10:00:00');
    }

    private function createArticle(): KnowbaseItem
    {
        return $this->createItem(KnowbaseItem::class, ['name' => 'Room', 'answer' => '<p>Room</p>']);
    }

    private function createRoom(RoomStore $store, int $knowbaseitems_id, string $language = ''): int
    {
        $rooms_id = $store->createRoom($knowbaseitems_id, $language);
        $this->assertIsInt($rooms_id);

        return $rooms_id;
    }

    /** @return array{RoomStore, int} A store and the id of an empty room. */
    private function emptyRoom(RoomLimits $limits = new RoomLimits()): array
    {
        $store = new RoomStore($limits);

        return [$store, $this->createRoom($store, $this->createArticle()->getID())];
    }

    /** @return array{RoomStore, int} A store and the id of a room that holds a seed of 4 bytes. */
    private function seededRoom(RoomLimits $limits = new RoomLimits()): array
    {
        [$store, $rooms_id] = $this->emptyRoom($limits);
        $store->transaction($rooms_id, static fn(LockedRoom $room) => $room->appendSeed('seed', 7, self::USER, self::TAB));

        return [$store, $rooms_id];
    }

    private function createTranslation(int $knowbaseitems_id): KnowbaseItemTranslation
    {
        return $this->createItem(KnowbaseItemTranslation::class, [
            'knowbaseitems_id' => $knowbaseitems_id,
            'language'         => 'fr_FR',
            'name'             => 'Salle',
            'answer'           => '<p>Salle</p>',
        ]);
    }

    private function push(RoomStore $store, int $rooms_id, string $payload): int
    {
        return $store->transaction(
            $rooms_id,
            static fn(LockedRoom $room) => $room->appendUpdate($payload, self::USER, self::TAB)
        );
    }

    private function reset(RoomStore $store, int $rooms_id): void
    {
        $store->transaction($rooms_id, static function (LockedRoom $room): void {
            $room->reset();
        });
    }

    /** @return array<string, mixed> */
    private function roomRow(int $rooms_id): array
    {
        global $DB;

        return $DB->request(['FROM' => Room::getTable(), 'WHERE' => ['id' => $rooms_id]])->current();
    }

    /** @return list<array<string, mixed>> */
    private function envelopeRows(int $rooms_id): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request([
            'FROM'  => Update::getTable(),
            'WHERE' => [Room::getForeignKeyField() => $rooms_id],
            'ORDER' => 'sequence',
        ])));
    }

    /** @param class-string<Throwable> $expected */
    private function assertThrows(string $expected, callable $request): void
    {
        try {
            $request();
        } catch (Throwable $e) {
            $this->assertInstanceOf($expected, $e);

            return;
        }
        $this->fail(sprintf('No %s was thrown.', $expected));
    }

    /**
     * Compares two JSON objects. The order of their keys is not compared: MySQL does not keep it.
     *
     * @param array<string, mixed>      $expected
     * @param array<string, mixed>|null $actual
     */
    private function assertSameJson(array $expected, ?array $actual): void
    {
        $this->assertIsArray($actual);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    private function assertRefused(ErrorCode $expected, callable $request): void
    {
        try {
            $request();
        } catch (CollaborationException $e) {
            $this->assertSame($expected, $e->error_code);
            $this->assertSame($expected->value, $e->getMessage());

            return;
        }
        $this->fail(sprintf('The request was not refused with %s.', $expected->value));
    }

    public function testARoomIsCreatedEmptyAndOnlyOnce(): void
    {
        $store = new RoomStore();
        $article_id = $this->createArticle()->getID();

        $rooms_id = $store->createRoom($article_id);

        $this->assertIsInt($rooms_id);
        $this->assertSame($rooms_id, $store->createRoom($article_id));
        $this->assertSame($rooms_id, $store->findRoomId($article_id));
        $room = $this->roomRow($rooms_id);
        $this->assertSame(1, $room['generation']);
        $this->assertSame(-1, $room['last_sequence']);
        $this->assertSame(0, $room['last_save_sequence']);
        $this->assertSame(Room::STATE_ACTIVE, $room['state']);
    }

    public function testNoRoomIsCreatedForAnArticleOrATranslationThatDoesNotExist(): void
    {
        $store = new RoomStore();
        $article_id = $this->createArticle()->getID();

        $this->assertNull($store->createRoom($article_id + 1000));
        $this->assertNull($store->createRoom($article_id, 'fr_FR'));
        $this->assertSame(0, countElementsInTable(Room::getTable(), ['knowbaseitems_id' => [$article_id, $article_id + 1000]]));
    }

    public function testEachLanguageHasItsOwnRoom(): void
    {
        $store = new RoomStore();
        $article_id = $this->createArticle()->getID();
        $this->createTranslation($article_id);

        $original = $store->createRoom($article_id);
        $french = $store->createRoom($article_id, 'fr_FR');

        $this->assertIsInt($french);
        $this->assertNotSame($original, $french);
        $this->assertSame($french, $store->findRoomId($article_id, 'fr_FR'));
    }

    public function testARoomThatDoesNotExistIsRefused(): void
    {
        $store = new RoomStore();

        $this->assertRefused(ErrorCode::RoomNotFound, static fn() => $store->transaction(999999, static fn() => null));
        $this->assertRefused(ErrorCode::RoomNotFound, static fn() => $store->read(999999, 1, -1));
    }

    public function testTheSeedIsTheFirstEnvelopeAndThereIsOnlyOne(): void
    {
        [$store, $rooms_id] = $this->emptyRoom();

        $sequence = $store->transaction(
            $rooms_id,
            static fn(LockedRoom $room) => $room->appendSeed('first', 7, self::USER, self::TAB)
        );
        $this->assertSame(0, $sequence);
        $this->assertRefused(ErrorCode::StaleSequence, static fn() => $store->transaction(
            $rooms_id,
            static fn(LockedRoom $room) => $room->appendSeed('second', 8, self::USER, 'tab-b')
        ));

        $room = $this->roomRow($rooms_id);
        $this->assertSame(0, $room['last_sequence']);
        $this->assertSame(7, $room['room_content_version']);
        $this->assertSame(5, $room['stored_bytes']);
        $this->assertSame('2030-01-01 10:00:00', $room['date_generation']);
        $envelopes = $this->envelopeRows($rooms_id);
        $this->assertCount(1, $envelopes);
        $this->assertSame('first', $envelopes[0]['payload']);
        $this->assertSame(Update::KIND_SEED, $envelopes[0]['kind']);
        $this->assertSame(RoomStore::PROTOCOL_VERSION, $envelopes[0]['protocol_version']);
    }

    public function testAnUpdateNeedsASeed(): void
    {
        [$store, $rooms_id] = $this->emptyRoom();

        $this->assertRefused(ErrorCode::SeedRequired, fn() => $this->push($store, $rooms_id, 'update'));
        $this->assertSame([], $this->envelopeRows($rooms_id));
    }

    public function testUpdatesTakeContiguousSequences(): void
    {
        [$store, $rooms_id] = $this->seededRoom();
        $payload = implode('', array_map(chr(...), range(0, 255)));

        $first = $this->push($store, $rooms_id, $payload);
        $second = $store->transaction($rooms_id, static fn(LockedRoom $room) => $room->appendUpdate('b', 4, 'tab-b'));

        $this->assertSame([1, 2], [$first, $second]);
        $envelopes = $this->envelopeRows($rooms_id);
        $this->assertSame([0, 1, 2], array_column($envelopes, 'sequence'));
        $this->assertSame($payload, $envelopes[1]['payload']);
        $this->assertSame(256, $envelopes[1]['payload_bytes']);
        $this->assertSame(4, $envelopes[2]['users_id']);
        $this->assertSame(4 + 256 + 1, $this->roomRow($rooms_id)['stored_bytes']);
    }

    public function testARequestForAnotherGenerationIsRefused(): void
    {
        [$store, $rooms_id] = $this->seededRoom();

        $this->assertRefused(ErrorCode::GenerationChanged, static fn() => $store->transaction(
            $rooms_id,
            static function (LockedRoom $room): void {
                $room->requireGeneration(2);
            }
        ));
        $this->assertRefused(ErrorCode::GenerationChanged, static fn() => $store->read($rooms_id, 2, -1));
    }

    public function testARefusedRequestChangesNothingAndUsesNoSequence(): void
    {
        [$store, $rooms_id] = $this->seededRoom(new RoomLimits(max_update_bytes: 10));
        $before = [$this->roomRow($rooms_id), $this->envelopeRows($rooms_id)];

        $this->assertRefused(ErrorCode::PayloadTooLarge, static fn() => $store->transaction(
            $rooms_id,
            static function (LockedRoom $room): void {
                $room->appendUpdate('accepted', self::USER, self::TAB);
                $room->appendUpdate('too large!!', self::USER, self::TAB);
            }
        ));

        $this->assertSame($before, [$this->roomRow($rooms_id), $this->envelopeRows($rooms_id)]);
        $next = $this->push($store, $rooms_id, 'next');
        $this->assertSame(1, $next);
    }

    public function testARoomAtItsSizeLimitOnlyAcceptsASaveInsideTheHeadroom(): void
    {
        [$store, $rooms_id] = $this->seededRoom(new RoomLimits(max_stored_bytes: 10, headroom_bytes: 6));
        $this->push($store, $rooms_id, '123456');

        $this->assertRefused(ErrorCode::RoomSizeLimit, fn() => $this->push($store, $rooms_id, 'x'));
        $limit = $store->transaction($rooms_id, static fn(LockedRoom $room) => $room->getLimitReached());
        $this->assertSame(ErrorCode::RoomSizeLimit, $limit);

        $sequence = $store->transaction(
            $rooms_id,
            static fn(LockedRoom $room) => $room->appendUpdate('123456', self::USER, self::TAB, for_save: true)
        );
        $this->assertSame(2, $sequence);
        $this->assertRefused(ErrorCode::RoomSizeLimit, static fn() => $store->transaction(
            $rooms_id,
            static fn(LockedRoom $room) => $room->appendUpdate('x', self::USER, self::TAB, for_save: true)
        ));
        $this->assertSame(16, $this->roomRow($rooms_id)['stored_bytes']);
    }

    public function testARoomAtItsEnvelopeLimitAcceptsNoUpdate(): void
    {
        [$store, $rooms_id] = $this->seededRoom(new RoomLimits(max_envelopes: 2));
        $this->push($store, $rooms_id, 'a');

        $this->assertRefused(ErrorCode::RoomSizeLimit, fn() => $this->push($store, $rooms_id, 'b'));
    }

    public function testARoomAtItsAgeLimitAcceptsNoUpdate(): void
    {
        [$store, $rooms_id] = $this->seededRoom(new RoomLimits(max_age: 3600));

        $this->setCurrentTime('2030-01-01 10:59:59');
        $this->push($store, $rooms_id, 'a');

        $this->setCurrentTime('2030-01-01 11:00:00');
        $this->assertRefused(ErrorCode::RoomAgeLimit, fn() => $this->push($store, $rooms_id, 'b'));
    }

    public function testASaveIsRecordedAndChangesNoStoredEnvelope(): void
    {
        [$store, $rooms_id] = $this->seededRoom();
        $this->push($store, $rooms_id, 'a');
        $before = $this->envelopeRows($rooms_id);

        $sequence = $store->transaction($rooms_id, static function (LockedRoom $room): int {
            $room->appendUpdate('pending', self::USER, self::TAB, for_save: true);

            return $room->appendRevisionSaved(1, 8, self::USER, self::TAB, 'key-1', self::FINGERPRINT);
        });

        $this->assertSame(3, $sequence);
        $room = $this->roomRow($rooms_id);
        $this->assertSame(3, $room['last_sequence']);
        $this->assertSame(3, $room['last_save_sequence']);
        $this->assertSame(8, $room['room_content_version']);
        $after = $this->envelopeRows($rooms_id);
        $this->assertSame($before, array_slice($after, 0, 2));
        $this->assertSame(ControlType::RevisionSaved->value, $after[3]['control_type']);
        $this->assertNull($after[3]['payload']);
        $this->assertSameJson(['content_version' => 8, 'saved_through' => 1], json_decode($after[3]['control'], true));
    }

    public function testASaveOutsideTheKnownSequencesIsRefused(): void
    {
        [$store, $rooms_id] = $this->seededRoom();
        $store->transaction($rooms_id, static function (LockedRoom $room): void {
            $room->appendUpdate('a', self::USER, self::TAB);
            $room->appendRevisionSaved(1, 8, self::USER, self::TAB, 'key-1', self::FINGERPRINT);
        });

        foreach ([-1, 1, 3] as $saved_through) {
            $this->assertRefused(ErrorCode::StaleSequence, static fn() => $store->transaction(
                $rooms_id,
                static fn(LockedRoom $room) => $room->appendRevisionSaved($saved_through, 9, self::USER, self::TAB, 'key-2', self::FINGERPRINT)
            ));
        }
        $this->assertCount(3, $this->envelopeRows($rooms_id));
    }

    public function testASaveIsFoundOnlyByItsUserTabAndGeneration(): void
    {
        [$store, $rooms_id] = $this->seededRoom();
        $store->transaction(
            $rooms_id,
            static fn(LockedRoom $room) => $room->appendRevisionSaved(0, 8, self::USER, self::TAB, 'key-1', self::FINGERPRINT)
        );
        $find = static fn(int $user, string $tab, string $key): ?array => $store->transaction(
            $rooms_id,
            static fn(LockedRoom $room) => $room->findSave($user, $tab, $key)
        );

        $this->assertSame(
            ['sequence' => 1, 'content_version' => 8, 'saved_through' => 0, 'request_fingerprint' => self::FINGERPRINT, 'date' => '2030-01-01 10:00:00'],
            $find(self::USER, self::TAB, 'key-1')
        );
        $this->assertNull($find(self::USER, self::TAB, 'key-2'));
        $this->assertNull($find(self::USER, 'tab-b', 'key-1'));
        $this->assertNull($find(4, self::TAB, 'key-1'));

        $this->reset($store, $rooms_id);
        $this->assertNull($find(self::USER, self::TAB, 'key-1'));
    }

    public function testAnInvalidSaveKeyOrFingerprintIsNotStored(): void
    {
        [$store, $rooms_id] = $this->seededRoom();

        foreach ([['', self::FINGERPRINT], [str_repeat('k', 65), self::FINGERPRINT], ['key-1', 'not a hash'], ['key-1', self::FINGERPRINT . "\n"]] as [$key, $fingerprint]) {
            $this->assertThrows(InvalidArgumentException::class, static fn() => $store->transaction(
                $rooms_id,
                static fn(LockedRoom $room) => $room->appendRevisionSaved(0, 8, self::USER, self::TAB, $key, $fingerprint)
            ));
            $this->assertCount(1, $this->envelopeRows($rooms_id));
        }
    }

    public function testAResetEndsTheGenerationAndKeepsTheRoom(): void
    {
        [$store, $rooms_id] = $this->seededRoom();
        $store->writePresence($rooms_id, 1, self::USER, self::TAB, 'A user', true, true);
        $store->transaction($rooms_id, static function (LockedRoom $room): void {
            $room->appendRevisionSaved(0, 8, self::USER, self::TAB, 'key-1', self::FINGERPRINT);
            $room->startRestart(self::USER, self::TAB);
        });

        $this->reset($store, $rooms_id);

        $room = $this->roomRow($rooms_id);
        $this->assertSame(2, $room['generation']);
        $this->assertSame(-1, $room['last_sequence']);
        $this->assertSame(0, $room['last_save_sequence']);
        $this->assertSame(0, $room['stored_bytes']);
        $this->assertSame(Room::STATE_ACTIVE, $room['state']);
        $this->assertNull($room['restart_grace_end']);
        $this->assertNull($room['date_generation']);
        $this->assertSame([], $this->envelopeRows($rooms_id));
        $this->assertSame(0, countElementsInTable(Presence::getTable(), [Room::getForeignKeyField() => $rooms_id]));

        $sequence = $store->transaction($rooms_id, static fn(LockedRoom $room) => $room->appendSeed('seed', 8, self::USER, self::TAB));
        $this->assertSame(0, $sequence);
    }

    public function testARestartingRoomAcceptsUpdatesUntilTheEndOfTheGracePeriod(): void
    {
        [$store, $rooms_id] = $this->seededRoom(new RoomLimits(max_stored_bytes: 4, restart_grace_period: 5));
        $restart = static fn(): string => $store->transaction(
            $rooms_id,
            static fn(LockedRoom $room) => $room->startRestart(self::USER, self::TAB)
        );

        $this->assertSame('2030-01-01 10:00:05', $restart());
        $room = $this->roomRow($rooms_id);
        $this->assertSame(Room::STATE_RESTARTING, $room['state']);
        $this->assertSame(ControlType::RoomRestarting->value, $this->envelopeRows($rooms_id)[1]['control_type']);

        $this->setCurrentTime('2030-01-01 10:00:04');
        $this->assertSame('2030-01-01 10:00:05', $restart());
        $this->assertCount(2, $this->envelopeRows($rooms_id));
        $sequence = $this->push($store, $rooms_id, 'last');
        $this->assertSame(2, $sequence);

        $this->setCurrentTime('2030-01-01 10:00:05');
        $this->assertRefused(ErrorCode::RoomRestarting, fn() => $this->push($store, $rooms_id, 'late'));

        // The state does not expire.
        $this->setCurrentTime('2030-01-02 10:00:00');
        $this->assertSame(Room::STATE_RESTARTING, $this->roomRow($rooms_id)['state']);
        $this->assertTrue($store->transaction($rooms_id, static fn(LockedRoom $room) => $room->isRestartGracePeriodOver()));
    }

    public function testTheLastUpdatesOfARestartLeaveRoomForTheSave(): void
    {
        [$store, $rooms_id] = $this->seededRoom(new RoomLimits(max_stored_bytes: 10, headroom_bytes: 100));
        $grace_end = $store->transaction($rooms_id, static fn(LockedRoom $room) => $room->startRestart(self::USER, self::TAB));
        $control = json_decode($this->envelopeRows($rooms_id)[1]['control'], true);
        $this->assertSame(['grace_end' => strtotime($grace_end)], $control);

        // Half of the headroom: 10 + 50 bytes, of which the seed and the control already use a part.
        $used = $this->roomRow($rooms_id)['stored_bytes'];
        $this->assertSame(2, $this->push($store, $rooms_id, str_repeat('a', 60 - $used)));
        $this->assertRefused(ErrorCode::RoomSizeLimit, fn() => $this->push($store, $rooms_id, 'b'));

        $this->setCurrentTime('2030-01-01 10:00:05');
        $sequence = $store->transaction($rooms_id, static function (LockedRoom $room): int {
            $room->appendUpdate(str_repeat('p', 10), self::USER, self::TAB, for_save: true);

            return $room->appendRevisionSaved(3, 8, self::USER, self::TAB, 'key-9', self::FINGERPRINT);
        });
        $this->assertSame(4, $sequence);
    }

    public function testATabIdentifierThatDoesNotFitIsNotStored(): void
    {
        [$store, $rooms_id] = $this->seededRoom();
        $tab = str_repeat('t', 65);

        $this->assertThrows(InvalidArgumentException::class, static fn() => $store->transaction(
            $rooms_id,
            static fn(LockedRoom $room) => $room->appendUpdate('a', self::USER, $tab)
        ));
        $this->assertThrows(InvalidArgumentException::class, static fn() => $store->writePresence($rooms_id, 1, self::USER, $tab, 'A user', true, true));
        $this->assertCount(1, $this->envelopeRows($rooms_id));

        $store->writePresence($rooms_id, 1, self::USER, self::TAB, str_repeat('é', 300), true, true);
        $this->assertSame(1, countElementsInTable(Presence::getTable(), ['display_name' => str_repeat('é', 255)]));
    }

    public function testATranslationThatChangesLanguageLeavesItsRoom(): void
    {
        $store = new RoomStore();
        $article_id = $this->createArticle()->getID();
        $translation = $this->createTranslation($article_id);
        $french = $this->createRoom($store, $article_id, 'fr_FR');
        $store->transaction($french, static fn(LockedRoom $room) => $room->appendSeed('seed', 1, self::USER, self::TAB));

        $this->assertTrue($translation->update(['id' => $translation->getID(), 'name' => 'Renommée']));
        $this->assertSame($french, $store->findRoomId($article_id, 'fr_FR'));

        $this->assertTrue($translation->update(['id' => $translation->getID(), 'language' => 'fr_CA']));

        $this->assertNull($store->findRoomId($article_id, 'fr_FR'));
        $this->assertSame([], $this->envelopeRows($french));
        $this->assertNull($store->createRoom($article_id, 'fr_FR'));
        $this->assertIsInt($store->createRoom($article_id, 'fr_CA'));
    }

    public function testTheRestartingSaveIsRecognizedFromTheGenerationItEndedOnly(): void
    {
        [$store, $rooms_id] = $this->seededRoom();
        $result = ['content_version' => 8, 'saved_through' => 1];
        $store->transaction($rooms_id, static function (LockedRoom $room) use ($result): void {
            $room->startRestart(self::USER, self::TAB);
            $room->resetAfterRestart(self::USER, self::TAB, 'key-9', $result);
        });
        $replay = static fn(int $generation, int $user, string $tab, string $key): ?array => $store->transaction(
            $rooms_id,
            static fn(LockedRoom $room) => $room->findRestartReplay($generation, $user, $tab, $key)
        );

        $room = $this->roomRow($rooms_id);
        $this->assertSame(2, $room['generation']);
        $this->assertSame(Room::STATE_ACTIVE, $room['state']);
        $this->assertNull($room['restart_grace_end']);
        $this->assertSameJson($result, $replay(1, self::USER, self::TAB, 'key-9'));
        $this->assertNull($replay(1, self::USER, self::TAB, 'key-8'));
        $this->assertNull($replay(1, self::USER, 'tab-b', 'key-9'));
        $this->assertNull($replay(1, 4, self::TAB, 'key-9'));
        $this->assertNull($replay(2, self::USER, self::TAB, 'key-9'));

        $this->reset($store, $rooms_id);
        $this->assertNull($replay(1, self::USER, self::TAB, 'key-9'));
        $this->assertNull($replay(2, self::USER, self::TAB, 'key-9'));
    }

    public function testAReadReturnsTheEnvelopesInOrderOnePageAtATime(): void
    {
        [$store, $rooms_id] = $this->seededRoom(new RoomLimits(page_size: 2));
        $store->transaction($rooms_id, static function (LockedRoom $room): void {
            $room->appendUpdate("\x00\xff", self::USER, self::TAB);
            $room->appendRevisionSaved(1, 8, self::USER, self::TAB, 'key-1', self::FINGERPRINT);
            $room->appendUpdate('c', 4, 'tab-b');
        });

        $first = $store->read($rooms_id, 1, -1);
        $this->assertSame([0, 1], array_column($first['envelopes'], 'sequence'));
        $this->assertSame("\x00\xff", $first['envelopes'][1]['payload']);
        $this->assertSame(3, $first['last_sequence']);
        $this->assertSame(2, $first['last_save_sequence']);
        $this->assertSame(8, $first['room_content_version']);
        $this->assertSame(Room::STATE_ACTIVE, $first['state']);

        $second = $store->read($rooms_id, 1, 1);
        $this->assertSame([2, 3], array_column($second['envelopes'], 'sequence'));
        $this->assertSameJson(['content_version' => 8, 'saved_through' => 1], $second['envelopes'][0]['control']);
        $this->assertSame(ControlType::RevisionSaved->value, $second['envelopes'][0]['control_type']);
        $this->assertArrayNotHasKey('save_key', $second['envelopes'][0]);
        $this->assertArrayNotHasKey('request_fingerprint', $second['envelopes'][0]);
        $this->assertSame(4, $second['envelopes'][1]['users_id']);

        $this->assertSame([], $store->read($rooms_id, 1, 3)['envelopes']);
    }

    public function testAPresenceIsWrittenRefreshedAndRemoved(): void
    {
        global $DB;

        [$store, $rooms_id] = $this->seededRoom(new RoomLimits(max_cursor_bytes: 20, presence_lifetime: 30));
        $criteria = [Room::getForeignKeyField() => $rooms_id];

        $store->writePresence($rooms_id, 1, self::USER, self::TAB, 'A user', true, true, ['anchor' => 3], true);
        $this->setCurrentTime('2030-01-01 10:00:10');
        $store->writePresence($rooms_id, 1, self::USER, self::TAB, 'A user', true, false);

        $this->assertSame(1, countElementsInTable(Presence::getTable(), $criteria));
        $presence = $DB->request(['FROM' => Presence::getTable(), 'WHERE' => $criteria])->current();
        $this->assertSame('A user', $presence['display_name']);
        $this->assertSame(0, $presence['is_visible']);
        $this->assertNull($presence['cursor_state']);
        $this->assertSame('2030-01-01 10:00:00', $presence['date_last_activity']);
        $this->assertSame('2030-01-01 10:00:10', $presence['date_last_seen']);
        $this->assertSame('2030-01-01 10:00:40', $presence['date_expiration']);

        $this->assertRefused(ErrorCode::PayloadTooLarge, static fn() => $store->writePresence(
            $rooms_id,
            1,
            self::USER,
            self::TAB,
            'A user',
            true,
            true,
            ['anchor' => str_repeat('1', 20)]
        ));
        $this->assertRefused(ErrorCode::GenerationChanged, static fn() => $store->writePresence(
            $rooms_id,
            2,
            self::USER,
            self::TAB,
            'A user',
            true,
            true
        ));

        $store->removePresence($rooms_id, 1, self::USER, 'tab-b');
        $this->assertSame(1, countElementsInTable(Presence::getTable(), $criteria));
        $store->removePresence($rooms_id, 1, self::USER, self::TAB);
        $this->assertSame(0, countElementsInTable(Presence::getTable(), $criteria));
    }

    public function testALockedRoomIsNotUsableAfterItsTransaction(): void
    {
        [$store, $rooms_id] = $this->seededRoom();
        $room = $store->transaction($rooms_id, static fn(LockedRoom $room) => $room);

        $this->expectException(LogicException::class);
        $room->appendUpdate('late', self::USER, self::TAB);
    }

    public function testADeletedArticleLeavesNoRoom(): void
    {
        $store = new RoomStore();
        $article = $this->createArticle();
        $article_id = $article->getID();
        $this->createTranslation($article_id);
        $other = $this->createRoom($store, $this->createArticle()->getID());
        $rooms = [$this->createRoom($store, $article_id), $this->createRoom($store, $article_id, 'fr_FR')];
        foreach ([...$rooms, $other] as $rooms_id) {
            $store->transaction($rooms_id, static fn(LockedRoom $room) => $room->appendSeed('seed', 1, self::USER, self::TAB));
            $store->writePresence($rooms_id, 1, self::USER, self::TAB, 'A user', true, true);
        }

        $this->assertTrue($article->delete(['id' => $article_id], true));

        $this->assertSame(0, countElementsInTable(Room::getTable(), ['id' => $rooms]));
        $this->assertSame(0, countElementsInTable(Update::getTable(), [Room::getForeignKeyField() => $rooms]));
        $this->assertSame(0, countElementsInTable(Presence::getTable(), [Room::getForeignKeyField() => $rooms]));
        $this->assertCount(1, $this->envelopeRows($other));

        // A tab that is still open cannot create the room again.
        $this->assertNull($store->createRoom($article_id));
        $this->assertRefused(ErrorCode::RoomNotFound, static fn() => $store->read($rooms[0], 1, -1));
    }

    public function testADeletedTranslationLeavesTheRoomOfTheOtherLanguages(): void
    {
        $store = new RoomStore();
        $article_id = $this->createArticle()->getID();
        $translation = $this->createTranslation($article_id);
        $original = $this->createRoom($store, $article_id);
        $french = $this->createRoom($store, $article_id, 'fr_FR');
        foreach ([$original, $french] as $rooms_id) {
            $store->transaction($rooms_id, static fn(LockedRoom $room) => $room->appendSeed('seed', 1, self::USER, self::TAB));
        }

        $this->assertTrue($translation->delete(['id' => $translation->getID()], true));

        $this->assertNull($store->findRoomId($article_id, 'fr_FR'));
        $this->assertSame([], $this->envelopeRows($french));
        $this->assertSame($original, $store->findRoomId($article_id));
        $this->assertCount(1, $this->envelopeRows($original));
        $this->assertNull($store->createRoom($article_id, 'fr_FR'));
    }

    public function testADeletedUserLeavesTheContentWithoutAnAuthor(): void
    {
        [$store, $rooms_id] = $this->emptyRoom();
        $user = $this->createItem(User::class, ['name' => 'collaboration_editor']);
        $users_id = $user->getID();
        $store->transaction($rooms_id, static function (LockedRoom $room) use ($users_id): void {
            $room->appendSeed('seed', 1, self::USER, self::TAB);
            $room->appendUpdate('written', $users_id, 'tab-b');
            $room->startRestart($users_id, 'tab-b');
            $room->resetAfterRestart($users_id, 'tab-b', 'key-9', ['content_version' => 2]);
            $room->appendSeed('seed', 2, self::USER, self::TAB);
            $room->appendUpdate('written', $users_id, 'tab-b');
        });
        $store->writePresence($rooms_id, 2, $users_id, 'tab-b', 'An editor', true, true);
        $store->writePresence($rooms_id, 2, self::USER, self::TAB, 'A user', true, true);

        $this->assertTrue($user->delete(['id' => $users_id], true));

        $envelopes = $this->envelopeRows($rooms_id);
        $this->assertSame(['seed', 'written'], array_column($envelopes, 'payload'));
        $this->assertSame([self::USER, 0], array_column($envelopes, 'users_id'));
        $this->assertSame(0, countElementsInTable(Presence::getTable(), ['users_id' => $users_id]));
        $this->assertSame(1, countElementsInTable(Presence::getTable(), ['users_id' => self::USER]));
        $room = $this->roomRow($rooms_id);
        $this->assertSame(0, $room['users_id_last_restart']);
        $this->assertNull($room['last_restart_key']);
        $this->assertNull($room['last_restart_result']);
    }
}
