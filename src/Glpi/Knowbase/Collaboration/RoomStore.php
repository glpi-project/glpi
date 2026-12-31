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

namespace Glpi\Knowbase\Collaboration;

use Doctrine\DBAL\Exception\RetryableException;
use Glpi\Exception\Database\QueryException;
use Glpi\Exception\Database\StatementException;
use KnowbaseItem;
use KnowbaseItemTranslation;
use Session;
use Throwable;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\strtotime;

/**
 * Storage of the collaboration rooms.
 *
 * Rule of every transaction that changes a room: the lock of the room is its first statement, and the
 * lock of the article or of the translation, when one is needed, is its second. A row that may be
 * missing is created before the transaction.
 */
final class RoomStore
{
    public const PROTOCOL_VERSION = 1;

    /** Times a transaction is run when the database ends it on a deadlock. */
    private const MAX_ATTEMPTS = 3;

    public function __construct(private readonly RoomLimits $limits = new RoomLimits()) {}

    /**
     * Gives the room of an article in a language, and creates it empty when it does not exist.
     *
     * @param string $language Language of the translation, or an empty string for the article itself.
     *
     * @return int|null Null when the article or the translation does not exist: a tab that is still
     *                  open on a deleted article cannot create its room again.
     */
    public function createRoom(int $knowbaseitems_id, string $language = ''): ?int
    {
        global $DB;

        $rooms_id = $this->findRoomId($knowbaseitems_id, $language);
        if ($rooms_id !== null) {
            return $rooms_id;
        }
        if (!$this->targetExists($knowbaseitems_id, $language)) {
            return null;
        }

        try {
            $DB->insert(Room::getTable(), [
                'knowbaseitems_id' => $knowbaseitems_id,
                'language'         => $language,
                'date_creation'    => self::now(),
                'date_mod'         => self::now(),
            ]);
            $rooms_id = (int) $DB->insertId();
        } catch (QueryException|StatementException $e) {
            // Another request created the room at the same moment.
            $rooms_id = $this->findRoomId($knowbaseitems_id, $language) ?? throw $e;
        }

        // The article may have been deleted since the check. Its deletion removes the rooms that exist
        // at that moment, so a room created after it is removed here.
        if (!$this->targetExists($knowbaseitems_id, $language)) {
            $this->deleteRooms($knowbaseitems_id, $language);

            return null;
        }

        return $rooms_id;
    }

    public function findRoomId(int $knowbaseitems_id, string $language = ''): ?int
    {
        global $DB;

        $row = $DB->request([
            'SELECT' => 'id',
            'FROM'   => Room::getTable(),
            'WHERE'  => ['knowbaseitems_id' => $knowbaseitems_id, 'language' => $language],
        ])->current();

        return $row === null ? null : (int) $row['id'];
    }

    /**
     * Runs a change of a room in one transaction, with the room locked.
     *
     * Everything is rolled back when the callable throws: a refused request changes nothing and uses
     * no sequence.
     *
     * Not to be called inside a transaction that has already read: the lock must be its first
     * statement. Otherwise the database may refuse the change, or give this code an old view of the
     * room.
     *
     * @template T
     *
     * @param callable(LockedRoom): T $callback
     *
     * @return T
     *
     * @throws CollaborationException With `ROOM_NOT_FOUND` when the room does not exist.
     */
    public function transaction(int $rooms_id, callable $callback): mixed
    {
        global $DB;

        // A deadlock ends the whole transaction: it can only be run again by the code that opened it.
        $is_outermost = !$DB->getConnection()->isTransactionActive();

        for ($attempt = 1; ; $attempt++) {
            $DB->beginTransaction();
            try {
                $room = $this->lock($rooms_id);
                try {
                    $result = $callback($room);
                } finally {
                    $room->release();
                }
            } catch (Throwable $e) {
                try {
                    $DB->rollBack();
                } catch (Throwable) {
                    // The database has already ended the transaction. The first error is the one to report.
                }
                if ($is_outermost && $attempt < self::MAX_ATTEMPTS && self::isRetryable($e)) {
                    continue;
                }
                throw $e;
            }
            $DB->commit();

            return $result;
        }
    }

    /**
     * Reads the envelopes of a generation after a sequence, with the state of the room.
     *
     * The room is not locked: a read never waits for a save. At most one page is returned; the caller
     * asks again from the last sequence it received until it reaches `last_sequence`.
     *
     * Dates are in the time zone of the server, as stored: what is sent to a browser must not depend
     * on a time zone.
     *
     * @param int $after Last sequence that the reader already has, `-1` to start from the seed.
     *
     * @return array{
     *     generation: int,
     *     last_sequence: int,
     *     last_save_sequence: int,
     *     room_content_version: int,
     *     state: string,
     *     restart_grace_end: ?string,
     *     envelopes: list<array{
     *         sequence: int,
     *         kind: string,
     *         control_type: ?string,
     *         payload: ?string,
     *         control: ?array<string, mixed>,
     *         users_id: int,
     *         date: string
     *     }>
     * }
     *
     * @throws CollaborationException With `ROOM_NOT_FOUND` or `GENERATION_CHANGED`.
     */
    public function read(int $rooms_id, int $generation, int $after): array
    {
        global $DB;

        $room = $this->requireRoom($rooms_id, $generation);
        $state = [
            'generation'           => (int) $room['generation'],
            'last_sequence'        => (int) $room['last_sequence'],
            'last_save_sequence'   => (int) $room['last_save_sequence'],
            'room_content_version' => (int) $room['room_content_version'],
            'state'                => (string) $room['state'],
            'restart_grace_end'    => $room['restart_grace_end'],
        ];
        if ($after >= $state['last_sequence']) {
            // Most reads find nothing new: they cost one query.
            return $state + ['envelopes' => []];
        }

        // An envelope and the `last_sequence` of its room are committed together: nothing above the
        // value read here is returned, so the answer is consistent without a lock.
        $rows = $DB->request([
            'SELECT' => ['sequence', 'kind', 'control_type', 'payload', 'control', 'users_id', 'date'],
            'FROM'   => Update::getTable(),
            'WHERE'  => [
                Room::getForeignKeyField() => $rooms_id,
                'generation'               => $generation,
                ['sequence' => ['>', $after]],
                ['sequence' => ['<=', $state['last_sequence']]],
            ],
            'ORDER'  => 'sequence',
            'LIMIT'  => $this->limits->page_size,
        ]);

        $envelopes = [];
        foreach ($rows as $row) {
            $envelopes[] = [
                'sequence'     => (int) $row['sequence'],
                'kind'         => (string) $row['kind'],
                'control_type' => $row['control_type'],
                'payload'      => $row['payload'],
                'control'      => $row['control'] === null ? null : json_decode($row['control'], true),
                'users_id'     => (int) $row['users_id'],
                'date'         => (string) $row['date'],
            ];
        }

        return $state + ['envelopes' => $envelopes];
    }

    /**
     * Creates or refreshes the presence of a tab in a generation of a room.
     *
     * @param array<string, mixed>|null $cursor_state Cursor and selection of the tab.
     * @param bool                      $has_activity True when the user typed or moved the cursor: only
     *                                                the server dates the activity.
     *
     * @throws CollaborationException With `ROOM_NOT_FOUND`, `GENERATION_CHANGED` or `PAYLOAD_TOO_LARGE`.
     */
    public function writePresence(
        int $rooms_id,
        int $generation,
        int $users_id,
        string $tab,
        string $display_name,
        bool $is_admitted,
        bool $is_visible,
        ?array $cursor_state = null,
        bool $has_activity = false,
    ): void {
        global $DB;

        LockedRoom::assertValidTab($tab);

        $cursor_json = $cursor_state === null ? null : json_encode($cursor_state);
        if ($cursor_json !== null && strlen($cursor_json) > $this->limits->max_cursor_bytes) {
            throw new CollaborationException(ErrorCode::PayloadTooLarge);
        }

        $this->requireRoom($rooms_id, $generation);

        $now = self::now();
        $values = [
            'display_name'    => mb_substr($display_name, 0, 255),
            'is_admitted'     => (int) $is_admitted,
            'is_visible'      => (int) $is_visible,
            'cursor_state'    => $cursor_json,
            'date_last_seen'  => $now,
            'date_expiration' => date('Y-m-d H:i:s', strtotime($now) + $this->limits->presence_lifetime),
        ];
        if ($has_activity) {
            $values['date_last_activity'] = $now;
        }

        $key = [
            Room::getForeignKeyField() => $rooms_id,
            'generation'               => $generation,
            'users_id'                 => $users_id,
            'tab'                      => $tab,
        ];
        try {
            $DB->updateOrInsert(Presence::getTable(), $values, $key);
        } catch (StatementException) {
            // Another request of the same tab created the row at the same moment.
            $DB->update(Presence::getTable(), $values, $key);
        }
    }

    public function removePresence(int $rooms_id, int $generation, int $users_id, string $tab): void
    {
        global $DB;

        $DB->delete(Presence::getTable(), [
            Room::getForeignKeyField() => $rooms_id,
            'generation'               => $generation,
            'users_id'                 => $users_id,
            'tab'                      => $tab,
        ]);
    }

    /**
     * Removes the rooms of an article with their envelopes and presences.
     *
     * @param string|null $language Only the room of this language, or every room of the article.
     */
    public function deleteRooms(int $knowbaseitems_id, ?string $language = null): void
    {
        global $DB;

        $criteria = ['knowbaseitems_id' => $knowbaseitems_id];
        if ($language !== null) {
            $criteria['language'] = $language;
        }

        foreach ($DB->request(['SELECT' => 'id', 'FROM' => Room::getTable(), 'WHERE' => $criteria]) as $row) {
            try {
                $this->transaction((int) $row['id'], static fn(LockedRoom $room) => $room->delete());
            } catch (CollaborationException $e) {
                if ($e->error_code !== ErrorCode::RoomNotFound) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Removes what the rooms hold about a deleted user: their presences are removed and what they
     * wrote stays in the rooms without an author, until these rooms end.
     */
    public function forgetUser(int $users_id): void
    {
        global $DB;

        $DB->delete(Presence::getTable(), ['users_id' => $users_id]);
        $DB->update(Update::getTable(), ['users_id' => 0], ['users_id' => $users_id]);
        $DB->update(
            Room::getTable(),
            LockedRoom::NO_RESTART_SAVE,
            ['users_id_last_restart' => $users_id]
        );
    }

    private static function now(): string
    {
        return Session::getCurrentTime() ?? date('Y-m-d H:i:s');
    }

    /**
     * Reads the state of a room without a lock, for a request made for one of its generations.
     *
     * @return array<string, mixed>
     */
    private function requireRoom(int $rooms_id, int $generation): array
    {
        global $DB;

        $room = $DB->request([
            'SELECT' => ['generation', 'last_sequence', 'last_save_sequence', 'room_content_version', 'state', 'restart_grace_end'],
            'FROM'   => Room::getTable(),
            'WHERE'  => ['id' => $rooms_id],
        ])->current();
        if ($room === null) {
            throw new CollaborationException(ErrorCode::RoomNotFound);
        }
        if ((int) $room['generation'] !== $generation) {
            throw new CollaborationException(ErrorCode::GenerationChanged);
        }

        return $room;
    }

    private function lock(int $rooms_id): LockedRoom
    {
        global $DB;

        $now = self::now();

        // First statement of the transaction: writing the row locks it until the commit, whether a
        // value changes or not. The row is only read after it.
        $DB->update(Room::getTable(), ['date_mod' => $now], ['id' => $rooms_id]);

        $fields = $DB->request(['FROM' => Room::getTable(), 'WHERE' => ['id' => $rooms_id]])->current();
        if ($fields === null) {
            throw new CollaborationException(ErrorCode::RoomNotFound);
        }

        return new LockedRoom($fields, $this->limits, $now);
    }

    /**
     * @phpstan-impure The answer changes when the article or the translation is deleted.
     */
    private function targetExists(int $knowbaseitems_id, string $language): bool
    {
        return $language === ''
            ? countElementsInTable(KnowbaseItem::getTable(), ['id' => $knowbaseitems_id]) > 0
            : countElementsInTable(
                KnowbaseItemTranslation::getTable(),
                ['knowbaseitems_id' => $knowbaseitems_id, 'language' => $language]
            ) > 0;
    }

    private static function isRetryable(Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof RetryableException) {
                return true;
            }
        }

        return false;
    }
}
