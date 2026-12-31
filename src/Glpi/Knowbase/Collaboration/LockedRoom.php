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

use InvalidArgumentException;
use LogicException;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\strtotime;

/**
 * A room whose row is locked by the current transaction.
 *
 * Every change of a room goes through this class, so that a sequence is only assigned under the lock.
 * An instance is given by {@see RoomStore::transaction()} and is not usable after it.
 */
final class LockedRoom
{
    /** Columns of a room that hold no restarting save. */
    public const NO_RESTART_SAVE = [
        'last_restart_key'      => null,
        'users_id_last_restart' => 0,
        'last_restart_tab'      => null,
        'last_restart_result'   => null,
    ];

    private bool $locked = true;

    /**
     * @param array<string, mixed> $fields Row of the room, read under the lock.
     */
    public function __construct(
        private array $fields,
        private readonly RoomLimits $limits,
        private readonly string $now,
    ) {}

    public function getId(): int
    {
        return (int) $this->fields['id'];
    }

    public function getGeneration(): int
    {
        return (int) $this->fields['generation'];
    }

    /** Highest sequence stored in the generation, `-1` when it has no seed. */
    public function getLastSequence(): int
    {
        return (int) $this->fields['last_sequence'];
    }

    /** Sequence of the latest save of the generation, `0` when it has none. */
    public function getLastSaveSequence(): int
    {
        return (int) $this->fields['last_save_sequence'];
    }

    public function getStoredBytes(): int
    {
        return (int) $this->fields['stored_bytes'];
    }

    public function isRestarting(): bool
    {
        return $this->fields['state'] === Room::STATE_RESTARTING;
    }

    /** End of the time given to the editors to push their last edits, when the room is restarting. */
    public function getRestartGraceEnd(): ?string
    {
        return $this->fields['restart_grace_end'];
    }

    public function isRestartGracePeriodOver(): bool
    {
        return $this->isRestarting() && $this->now >= (string) $this->getRestartGraceEnd();
    }

    /**
     * Refuses a request made for another generation than the current one.
     */
    public function requireGeneration(int $generation): void
    {
        if ($generation !== $this->getGeneration()) {
            throw new CollaborationException(ErrorCode::GenerationChanged);
        }
    }

    /**
     * Limit that the room has reached, if any. A room at a limit only accepts what ends it.
     */
    public function getLimitReached(): ?ErrorCode
    {
        if (
            $this->getStoredBytes() >= $this->limits->max_stored_bytes
            || $this->getLastSequence() + 1 >= $this->limits->max_envelopes
        ) {
            return ErrorCode::RoomSizeLimit;
        }

        $start = $this->fields['date_generation'];
        if ($start !== null && strtotime($this->now) - strtotime($start) >= $this->limits->max_age) {
            return ErrorCode::RoomAgeLimit;
        }

        return null;
    }

    /**
     * Stores the first document of the generation.
     *
     * @param int $content_version Version of the saved answer that the seed was built from.
     */
    public function appendSeed(string $payload, int $content_version, int $users_id, string $tab): int
    {
        if ($this->getLastSequence() !== -1) {
            throw new CollaborationException(ErrorCode::StaleSequence);
        }
        if ($payload === '' || strlen($payload) > $this->limits->max_stored_bytes) {
            throw new CollaborationException(ErrorCode::PayloadTooLarge);
        }

        return $this->append(
            ['kind' => Update::KIND_SEED, 'payload' => $payload, 'content_version' => $content_version],
            $users_id,
            $tab,
            ['room_content_version' => $content_version, 'date_generation' => $this->now]
        );
    }

    /**
     * Stores one update of the document.
     *
     * @param bool $for_save True for the update that a save brings with it: a save that was accepted
     *                       always completes, inside the reserved headroom.
     */
    public function appendUpdate(string $payload, int $users_id, string $tab, bool $for_save = false): int
    {
        if ($payload === '') {
            throw new InvalidArgumentException('An update cannot be empty.');
        }
        if (!$for_save && strlen($payload) > $this->limits->max_update_bytes) {
            throw new CollaborationException(ErrorCode::PayloadTooLarge);
        }
        $this->requireSeed();
        if (!$for_save) {
            if ($this->isRestarting()) {
                // Last edits are accepted until the end of the grace period, also above the limit. They
                // only use half of the headroom: the other half is kept for the restarting save.
                if ($this->isRestartGracePeriodOver()) {
                    throw new CollaborationException(ErrorCode::RoomRestarting);
                }
                $grace_limit = $this->limits->max_stored_bytes + intdiv($this->limits->headroom_bytes, 2);
                if ($this->getStoredBytes() + strlen($payload) > $grace_limit) {
                    throw new CollaborationException(ErrorCode::RoomSizeLimit);
                }
            } elseif (($limit = $this->getLimitReached()) !== null) {
                throw new CollaborationException($limit);
            }
        }

        return $this->append(['kind' => Update::KIND_UPDATE, 'payload' => $payload], $users_id, $tab);
    }

    /**
     * Records that the article was saved. No stored envelope is changed or removed.
     *
     * @param int    $saved_through       Last sequence that the saver had integrated.
     * @param int    $content_version     Version of the saved answer after the save.
     * @param string $save_key            Key of the capture, to recognize a retry of the same save.
     * @param string $request_fingerprint SHA-256 of the request, to tell a retry from another request.
     */
    public function appendRevisionSaved(
        int $saved_through,
        int $content_version,
        int $users_id,
        string $tab,
        string $save_key,
        string $request_fingerprint,
    ): int {
        if ($save_key === '' || strlen($save_key) > 64 || !preg_match('/^[0-9a-f]{64}\z/', $request_fingerprint)) {
            throw new InvalidArgumentException('Invalid save key or request fingerprint.');
        }
        $this->requireSeed();
        if ($saved_through < $this->getLastSaveSequence() || $saved_through > $this->getLastSequence()) {
            throw new CollaborationException(ErrorCode::StaleSequence);
        }

        $sequence = $this->getLastSequence() + 1;

        return $this->append(
            [
                'kind'                => Update::KIND_CONTROL,
                'control_type'        => ControlType::RevisionSaved->value,
                'control'             => json_encode([
                    'content_version' => $content_version,
                    'saved_through'   => $saved_through,
                ]),
                'content_version'     => $content_version,
                'save_key'            => $save_key,
                'request_fingerprint' => $request_fingerprint,
            ],
            $users_id,
            $tab,
            ['last_save_sequence' => $sequence, 'room_content_version' => $content_version]
        );
    }

    /**
     * Finds the save that a tab made with a key, in the current generation only.
     *
     * @return array{sequence: int, content_version: int, saved_through: int, request_fingerprint: string, date: string}|null
     */
    public function findSave(int $users_id, string $tab, string $save_key): ?array
    {
        global $DB;

        $this->assertLocked();

        $row = $DB->request([
            'SELECT' => ['sequence', 'content_version', 'control', 'request_fingerprint', 'date'],
            'FROM'   => Update::getTable(),
            'WHERE'  => [
                Room::getForeignKeyField() => $this->getId(),
                'generation'               => $this->getGeneration(),
                'users_id'                 => $users_id,
                'tab'                      => $tab,
                'save_key'                 => $save_key,
            ],
        ])->current();
        if ($row === null) {
            return null;
        }

        return [
            'sequence'            => (int) $row['sequence'],
            'content_version'     => (int) $row['content_version'],
            'saved_through'       => (int) json_decode($row['control'], true)['saved_through'],
            'request_fingerprint' => (string) $row['request_fingerprint'],
            'date'                => (string) $row['date'],
        ];
    }

    /**
     * Puts the room in its restarting state and tells it to the editors.
     *
     * @return string End of the time given to the editors to push their last edits.
     */
    public function startRestart(int $users_id, string $tab): string
    {
        $this->requireSeed();
        if ($this->isRestarting()) {
            // The state does not expire, and a second request does not give more time.
            return (string) $this->getRestartGraceEnd();
        }

        $grace_end = date('Y-m-d H:i:s', strtotime($this->now) + $this->limits->restart_grace_period);
        $this->append(
            [
                'kind'         => Update::KIND_CONTROL,
                'control_type' => ControlType::RoomRestarting->value,
                // A Unix time: the browsers of the editors are not all in the time zone of the server.
                'control'      => json_encode(['grace_end' => strtotime($grace_end)]),
            ],
            $users_id,
            $tab,
            ['state' => Room::STATE_RESTARTING, 'restart_grace_end' => $grace_end]
        );

        return $grace_end;
    }

    /**
     * Ends the generation: its envelopes and presences are removed and the next one starts empty.
     * The restarting save that a previous generation recorded is forgotten.
     */
    public function reset(): void
    {
        $this->endGeneration(self::NO_RESTART_SAVE);
    }

    /**
     * Ends the generation after its restarting save, and records this save: its author may send it
     * again from the generation that just ended.
     *
     * @param array<string, mixed> $result What the save answered.
     */
    public function resetAfterRestart(int $users_id, string $tab, string $save_key, array $result): void
    {
        $this->endGeneration([
            'last_restart_key'      => $save_key,
            'users_id_last_restart' => $users_id,
            'last_restart_tab'      => $tab,
            'last_restart_result'   => json_encode($result),
        ]);
    }

    /**
     * Finds the answer of the restarting save that ended the generation of a request.
     *
     * @param int $generation Generation that the request was made for.
     *
     * @return array<string, mixed>|null
     */
    public function findRestartReplay(int $generation, int $users_id, string $tab, string $save_key): ?array
    {
        if (
            $generation + 1 !== $this->getGeneration()
            || $this->fields['last_restart_key'] !== $save_key
            || (int) $this->fields['users_id_last_restart'] !== $users_id
            || $this->fields['last_restart_tab'] !== $tab
        ) {
            return null;
        }

        return json_decode((string) $this->fields['last_restart_result'], true);
    }

    /**
     * Removes the room with everything it holds. Used when its article or translation is deleted.
     */
    public function delete(): void
    {
        global $DB;

        $this->assertLocked();

        $this->deleteContent();
        $DB->delete(Room::getTable(), ['id' => $this->getId()]);
        $this->locked = false;
    }

    /**
     * @internal Called by the store when the transaction ends.
     */
    public function release(): void
    {
        $this->locked = false;
    }

    /**
     * @param array<string, mixed> $room_changes
     */
    private function endGeneration(array $room_changes): void
    {
        global $DB;

        $this->assertLocked();

        $this->deleteContent();
        $this->updateRoom($room_changes + [
            'generation'         => $this->getGeneration() + 1,
            'last_sequence'      => -1,
            'last_save_sequence' => 0,
            'stored_bytes'       => 0,
            'state'              => Room::STATE_ACTIVE,
            'restart_grace_end'  => null,
            'date_generation'    => null,
        ]);
    }

    /**
     * @internal The identifier of a tab comes from its token; this is a last check before storage.
     */
    public static function assertValidTab(string $tab): void
    {
        if ($tab === '' || strlen($tab) > 64) {
            throw new InvalidArgumentException('Invalid tab identifier.');
        }
    }

    private function requireSeed(): void
    {
        if ($this->getLastSequence() === -1) {
            throw new CollaborationException(ErrorCode::SeedRequired);
        }
    }

    private function deleteContent(): void
    {
        global $DB;

        $DB->delete(Update::getTable(), [Room::getForeignKeyField() => $this->getId()]);
        $DB->delete(Presence::getTable(), [Room::getForeignKeyField() => $this->getId()]);
    }

    /**
     * Inserts one envelope at the next sequence.
     *
     * @param array<string, int|string> $envelope
     * @param array<string, mixed>      $room_changes
     */
    private function append(array $envelope, int $users_id, string $tab, array $room_changes = []): int
    {
        global $DB;

        $this->assertLocked();
        self::assertValidTab($tab);

        $bytes = strlen((string) ($envelope['payload'] ?? $envelope['control']));
        if ($this->getStoredBytes() + $bytes > $this->limits->max_stored_bytes + $this->limits->headroom_bytes) {
            throw new CollaborationException(ErrorCode::RoomSizeLimit);
        }

        $sequence = $this->getLastSequence() + 1;
        $row = $envelope + [
            Room::getForeignKeyField() => $this->getId(),
            'generation'               => $this->getGeneration(),
            'sequence'                 => $sequence,
            'protocol_version'         => RoomStore::PROTOCOL_VERSION,
            'payload_bytes'            => $bytes,
            'users_id'                 => $users_id,
            'tab'                      => $tab,
            'date'                     => $this->now,
        ];

        $DB->insert(Update::getTable(), $row);

        $this->updateRoom($room_changes + [
            'last_sequence' => $sequence,
            'stored_bytes'  => $this->getStoredBytes() + $bytes,
        ]);

        return $sequence;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function updateRoom(array $changes): void
    {
        global $DB;

        $DB->update(Room::getTable(), $changes, ['id' => $this->getId()]);
        $this->fields = $changes + $this->fields;
    }

    private function assertLocked(): void
    {
        if (!$this->locked) {
            throw new LogicException('The room is not locked anymore.');
        }
    }
}
