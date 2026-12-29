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

namespace Glpi\Tests\CollabSpike;

use Doctrine\DBAL\Connection;
use Glpi\RichText\RichText;
use KnowbaseItem;
use KnowbaseItem_Revision;
use RuntimeException;
use Throwable;

/**
 * P0.3 spike: disposable prototype of the collaboration relay of the P0.1 specification,
 * on the real database and the real article save. Not meant to be merged.
 *
 * Left out on purpose: tokens, rights, protocol version and rate limits (P0.4), cursors,
 * translations rooms. A "token" here is the plain array returned by join().
 */
final class Relay
{
    public const ROOMS     = 'glpi_spike_collab_rooms';
    public const ENVELOPES = 'glpi_spike_collab_envelopes';
    public const VERSIONS  = 'glpi_spike_collab_versions';
    public const PRESENCES = 'glpi_spike_collab_presences';

    /** Stored bytes at which pushes are refused. */
    public int $size_limit = 1_000_000;
    /** Bytes kept above the limit so that a save started below it can finish. */
    public int $headroom = 100_000;
    /** Seconds given to editors to push their last edits before a restarting save. */
    public float $grace_period = 0.3;
    /** Name of the write after which the next save throws, to test rollback. */
    public ?string $fail_after = null;
    /** Called with the name of each step of a save, to open race windows in tests. */
    public ?\Closure $on_step = null;

    private Connection $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB->getConnection();
    }

    public static function createSchema(): void
    {
        global $DB;
        $db = $DB->getConnection();
        self::dropSchema();
        $db->executeStatement('CREATE TABLE ' . self::ROOMS . ' (
            id int unsigned NOT NULL AUTO_INCREMENT,
            knowbaseitems_id int unsigned NOT NULL,
            generation int unsigned NOT NULL DEFAULT 1,
            last_sequence int NOT NULL DEFAULT -1,
            last_save_sequence int NOT NULL DEFAULT 0,
            room_content_version int unsigned NOT NULL DEFAULT 0,
            stored_bytes bigint unsigned NOT NULL DEFAULT 0,
            state varchar(16) NOT NULL DEFAULT "open",
            grace_end double DEFAULT NULL,
            restart_key varchar(64) DEFAULT NULL,
            restart_owner varchar(64) DEFAULT NULL,
            restart_result text DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY article (knowbaseitems_id)
        ) ENGINE=InnoDB');
        $db->executeStatement('CREATE TABLE ' . self::ENVELOPES . ' (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            rooms_id int unsigned NOT NULL,
            generation int unsigned NOT NULL,
            sequence int NOT NULL,
            kind varchar(16) NOT NULL,
            owner varchar(64) NOT NULL,
            payload longblob NOT NULL,
            meta text DEFAULT NULL,
            save_key varchar(64) DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY position (rooms_id, generation, sequence),
            KEY save_key (rooms_id, generation, save_key)
        ) ENGINE=InnoDB');
        $db->executeStatement('CREATE TABLE ' . self::VERSIONS . ' (
            knowbaseitems_id int unsigned NOT NULL,
            content_version int unsigned NOT NULL DEFAULT 1,
            PRIMARY KEY (knowbaseitems_id)
        ) ENGINE=InnoDB');
        $db->executeStatement('CREATE TABLE ' . self::PRESENCES . ' (
            rooms_id int unsigned NOT NULL,
            generation int unsigned NOT NULL,
            owner varchar(64) NOT NULL,
            PRIMARY KEY (rooms_id, generation, owner)
        ) ENGINE=InnoDB');
    }

    public static function dropSchema(): void
    {
        global $DB;
        foreach ([self::ROOMS, self::ENVELOPES, self::VERSIONS, self::PRESENCES] as $table) {
            $DB->getConnection()->executeStatement("DROP TABLE IF EXISTS $table");
        }
    }

    /** Hash of the non-answer fields of the article (D47). */
    public static function formVersion(string $name, ?string $illustration): string
    {
        return hash('sha256', json_encode([$name, $illustration]));
    }

    public function contentVersion(int $article_id): int
    {
        $this->db->executeStatement(
            'INSERT IGNORE INTO ' . self::VERSIONS . ' (knowbaseitems_id) VALUES (?)',
            [$article_id]
        );
        return (int) $this->db->fetchOne(
            'SELECT content_version FROM ' . self::VERSIONS . ' WHERE knowbaseitems_id = ?',
            [$article_id]
        );
    }

    /**
     * @return array{ok: true, token: array, generation: int, last_sequence: int, room_content_version: int}
     */
    public function join(int $article_id, int $user, string $tab): array
    {
        // Rows are created outside the transaction. Inside it, the room lock must be the first
        // statement: a read or an INSERT IGNORE made before it deadlocks with another join, or
        // fails with "Record has changed since last read" (snapshot isolation of MariaDB >= 11.6).
        $version = $this->contentVersion($article_id);
        $this->db->executeStatement(
            'INSERT IGNORE INTO ' . self::ROOMS . ' (knowbaseitems_id, room_content_version) VALUES (?, ?)',
            [$article_id, $version]
        );

        return $this->transaction(function () use ($article_id, $user, $tab) {
            $room = $this->lockRoomOfArticle($article_id);
            $this->db->executeStatement(
                'INSERT IGNORE INTO ' . self::PRESENCES . ' (rooms_id, generation, owner) VALUES (?, ?, ?)',
                [$room['id'], $room['generation'], "$user:$tab"]
            );
            return [
                'ok' => true,
                'token' => [
                    'room' => (int) $room['id'],
                    'article' => $article_id,
                    'generation' => (int) $room['generation'],
                    'user' => $user,
                    'tab' => $tab,
                ],
            ] + $this->metadata($room);
        });
    }

    public function seed(array $token, int $base_content_version, string $payload): array
    {
        return $this->transaction(function () use ($token, $base_content_version, $payload) {
            $room = $this->lockRoom($token);
            if (($error = $this->checkGeneration($token, $room)) !== null) {
                return $error;
            }
            if ((int) $room['last_sequence'] !== -1) {
                // D60: the stored seed is the reference, whatever the version sent.
                return $this->error('STALE_SEQUENCE', true, $room);
            }
            if ($base_content_version !== $this->contentVersion($token['article'])) {
                return $this->error('STALE_CONTENT', true, $room);
            }
            $this->append($room, 'seed', $token, $payload, ['kind' => 'seed', 'content_version' => $base_content_version]);
            $this->db->executeStatement(
                'UPDATE ' . self::ROOMS . ' SET room_content_version = ? WHERE id = ?',
                [$base_content_version, $room['id']]
            );
            return ['ok' => true, 'sequence' => 0];
        });
    }

    public function push(array $token, string $payload): array
    {
        return $this->transaction(function () use ($token, $payload) {
            $room = $this->lockRoom($token);
            if (($error = $this->checkGeneration($token, $room)) !== null) {
                return $error;
            }
            if ((int) $room['last_sequence'] === -1) {
                return $this->error('SEED_REQUIRED', true, $room);
            }
            if ($room['state'] === 'restarting' && microtime(true) >= (float) $room['grace_end']) {
                return $this->error('ROOM_RESTARTING', false, $room);
            }
            if ((int) $room['stored_bytes'] >= $this->size_limit) {
                return $this->error('ROOM_SIZE_LIMIT', false, $room);
            }
            return ['ok' => true, 'sequence' => $this->append($room, 'update', $token, $payload)];
        });
    }

    public function pull(array $token, int $after): array
    {
        // No lock: a pull never waits for a save. One snapshot gives a consistent view.
        return $this->transaction(function () use ($token, $after) {
            $room = $this->db->fetchAssociative('SELECT * FROM ' . self::ROOMS . ' WHERE id = ?', [$token['room']]);
            if ($room === false) {
                return ['ok' => false, 'code' => 'ROOM_NOT_FOUND', 'retry' => false];
            }
            if (($error = $this->checkGeneration($token, $room)) !== null) {
                return $error;
            }
            $rows = $this->db->fetchAllAssociative(
                'SELECT sequence, kind, owner, payload, meta FROM ' . self::ENVELOPES
                . ' WHERE rooms_id = ? AND generation = ? AND sequence > ? ORDER BY sequence',
                [$room['id'], $room['generation'], $after]
            );
            $envelopes = array_map(static fn(array $row): array => [
                'sequence' => (int) $row['sequence'],
                'kind' => $row['kind'],
                'owner' => $row['owner'],
                'payload' => $row['payload'],
                'meta' => $row['meta'] === null ? null : json_decode($row['meta'], true),
            ], $rows);
            return ['ok' => true, 'envelopes' => $envelopes] + $this->metadata($room);
        });
    }

    /**
     * @param array{html: string, name: string, illustration?: ?string, b: int, p: string,
     *     base_content_version: int, form_version: string, save_key: string, restart?: bool} $request
     */
    public function save(array $token, array $request): array
    {
        $restart = $request['restart'] ?? false;
        $owner = $token['user'] . ':' . $token['tab'];
        $fingerprint = hash('sha256', json_encode([
            $request['html'], $request['name'], $request['illustration'] ?? null, $request['b'],
            base64_encode($request['p']), $request['base_content_version'], $request['form_version'], $restart,
        ]));

        return $this->transaction(function () use ($token, $request, $restart, $owner, $fingerprint) {
            $room = $this->lockRoom($token);
            $this->step('room_locked');

            if ((int) $room['generation'] !== $token['generation']) {
                // D33: the retry of the save that ended the previous generation is recognized.
                if (
                    $restart
                    && (int) $room['generation'] === $token['generation'] + 1
                    && $room['restart_key'] === $request['save_key']
                    && $room['restart_owner'] === $owner
                ) {
                    return ['replayed' => true] + json_decode($room['restart_result'], true);
                }
                return $this->error('GENERATION_CHANGED', false, $room);
            }

            // Article lock: always after the room lock, and before the first plain read of the
            // transaction, so that no row is locked after the transaction has taken its snapshot.
            $current = $this->db->fetchAssociative(
                'SELECT name, illustration, answer FROM glpi_knowbaseitems WHERE id = ? FOR UPDATE',
                [$token['article']]
            );
            $this->step('article_locked');

            $previous = $this->db->fetchAssociative(
                'SELECT sequence, owner, meta FROM ' . self::ENVELOPES
                . ' WHERE rooms_id = ? AND generation = ? AND save_key = ? AND owner = ?',
                [$room['id'], $room['generation'], $request['save_key'], $owner]
            );
            if ($previous !== false) {
                $meta = json_decode($previous['meta'], true);
                if ($meta['fingerprint'] !== $fingerprint) {
                    return $this->error('IDEMPOTENCY_CONFLICT', false, $room);
                }
                return ['ok' => true, 'replayed' => true] + $meta['result'];
            }

            if ((int) $room['last_sequence'] === -1) {
                return $this->error('SEED_REQUIRED', true, $room);
            }
            if ($request['b'] < (int) $room['last_save_sequence'] || $request['b'] > (int) $room['last_sequence']) {
                return $this->error('STALE_SEQUENCE', true, $room);
            }
            if ($request['base_content_version'] !== (int) $room['room_content_version']) {
                return $this->error('STALE_CONTENT', false, $room);
            }

            if ($restart) {
                if ($room['state'] !== 'restarting' || microtime(true) < (float) $room['grace_end']) {
                    return $this->error('ROOM_RESTARTING', true, $room);
                }
                if ($request['b'] !== (int) $room['last_sequence']) {
                    return $this->error('STALE_SEQUENCE', true, $room);
                }
            } elseif ((int) $room['stored_bytes'] >= $this->size_limit) {
                // D57: only a save started below the limit may use the headroom.
                return $this->error('ROOM_SIZE_LIMIT', false, $room);
            } elseif ($room['state'] === 'restarting') {
                return $this->error('ROOM_RESTARTING', false, $room);
            }

            if ($current === false) {
                return ['ok' => false, 'code' => 'ROOM_NOT_FOUND', 'retry' => false];
            }
            if ($request['form_version'] !== self::formVersion($current['name'], $current['illustration'])) {
                return $this->error('STALE_FORM', true, $room) + [
                    'current' => ['name' => $current['name'], 'illustration' => $current['illustration']],
                ];
            }

            $answer = RichText::getSafeHtml($request['html']);
            $answer_changed = $answer !== $current['answer'];
            $_SESSION['glpiID'] = $token['user'];
            $article = new KnowbaseItem();
            if (!$article->getFromDB($token['article'])) {
                throw new RuntimeException('Article not found after lock');
            }
            $input = ['id' => $token['article'], 'answer' => $answer, 'name' => $request['name']];
            if ($answer_changed) {
                // The saver becomes the author of the current version.
                $input['users_id'] = $token['user'];
            }
            if (array_key_exists('illustration', $request)) {
                $input['illustration'] = $request['illustration'];
            }
            if (!$article->update($input)) {
                throw new RuntimeException('Article update failed');
            }
            $this->failIf('article');

            $content_version = $this->contentVersion($token['article']);
            if ($answer_changed) {
                $content_version++;
                $this->db->executeStatement(
                    'UPDATE ' . self::VERSIONS . ' SET content_version = ? WHERE knowbaseitems_id = ?',
                    [$content_version, $token['article']]
                );
            }
            $this->failIf('version');

            if ($request['p'] !== '') {
                $this->append($room, 'update', $token, $request['p']);
                $room['last_sequence']++;
                $this->failIf('pending');
            }
            $result = [
                'content_version' => $content_version,
                'saved_through' => $request['b'],
                'sequence' => (int) $room['last_sequence'] + 1,
                'author' => $token['user'],
            ];
            $this->append($room, 'control', $token, 'revision_saved', [
                'kind' => 'revision_saved',
                'fingerprint' => $fingerprint,
                'result' => $result,
            ], $request['save_key']);
            $this->db->executeStatement(
                'UPDATE ' . self::ROOMS . ' SET last_save_sequence = ?, room_content_version = ? WHERE id = ?',
                [$result['sequence'], $content_version, $room['id']]
            );
            $this->failIf('control');

            if ($restart) {
                $this->resetLocked($room);
                $this->db->executeStatement(
                    'UPDATE ' . self::ROOMS . ' SET restart_key = ?, restart_owner = ?, restart_result = ? WHERE id = ?',
                    [$request['save_key'], $owner, json_encode(['ok' => true] + $result), $room['id']]
                );
                $this->failIf('reset');
            }
            $this->step('before_commit');

            return ['ok' => true, 'replayed' => false] + $result;
        });
    }

    public function restart(array $token): array
    {
        return $this->transaction(function () use ($token) {
            $room = $this->lockRoom($token);
            if (($error = $this->checkGeneration($token, $room)) !== null) {
                return $error;
            }
            if ((int) $room['last_sequence'] === -1) {
                return $this->error('SEED_REQUIRED', true, $room);
            }
            if ($room['state'] !== 'restarting') {
                $room['grace_end'] = microtime(true) + $this->grace_period;
                $this->db->executeStatement(
                    'UPDATE ' . self::ROOMS . ' SET state = "restarting", grace_end = ? WHERE id = ?',
                    [$room['grace_end'], $room['id']]
                );
                $this->append($room, 'control', $token, 'room_restarting', ['kind' => 'room_restarting']);
            }
            return ['ok' => true, 'grace_end' => (float) $room['grace_end']];
        });
    }

    public function leave(array $token): array
    {
        $this->db->executeStatement(
            'DELETE FROM ' . self::PRESENCES . ' WHERE rooms_id = ? AND generation = ? AND owner = ?',
            [$token['room'], $token['generation'], $token['user'] . ':' . $token['tab']]
        );
        return ['ok' => true];
    }

    /** Automatic action: resets the room only if nobody is present once the room is locked. */
    public function purge(int $article_id): bool
    {
        return $this->transaction(function () use ($article_id) {
            $room = $this->lockRoomOfArticle($article_id);
            $present = (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM ' . self::PRESENCES . ' WHERE rooms_id = ? AND generation = ?',
                [$room['id'], $room['generation']]
            );
            if ($present > 0 || (int) $room['last_sequence'] === -1) {
                return false;
            }
            $this->resetLocked($room);
            return true;
        });
    }

    /** Restore of a revision: saves it and resets the room in one transaction. */
    public function restore(int $article_id, int $revision_id, int $user): void
    {
        $this->transaction(function () use ($article_id, $revision_id, $user) {
            $room = $this->lockRoomOfArticle($article_id);
            $this->db->fetchOne('SELECT id FROM glpi_knowbaseitems WHERE id = ? FOR UPDATE', [$article_id]);
            $_SESSION['glpiID'] = $user;
            $revision = new KnowbaseItem_Revision();
            $article = new KnowbaseItem();
            if (!$revision->getFromDB($revision_id) || !$article->getFromDB($article_id)) {
                throw new RuntimeException('Revision or article not found');
            }
            if (!$article->update(['id' => $article_id, 'answer' => $revision->fields['answer']])) {
                throw new RuntimeException('Restore failed');
            }
            $this->db->executeStatement(
                'UPDATE ' . self::VERSIONS . ' SET content_version = content_version + 1 WHERE knowbaseitems_id = ?',
                [$article_id]
            );
            $this->resetLocked($room);
            $this->db->executeStatement(
                'UPDATE ' . self::ROOMS . ' SET room_content_version = ? WHERE id = ?',
                [$this->contentVersion($article_id), $room['id']]
            );
        });
    }

    /** Reset alone, as done by the last editor's Cancel. */
    public function reset(int $article_id): void
    {
        $this->transaction(fn() => $this->resetLocked($this->lockRoomOfArticle($article_id)));
    }

    private function resetLocked(array $room): void
    {
        $this->db->executeStatement(
            'DELETE FROM ' . self::ENVELOPES . ' WHERE rooms_id = ? AND generation = ?',
            [$room['id'], $room['generation']]
        );
        $this->db->executeStatement('DELETE FROM ' . self::PRESENCES . ' WHERE rooms_id = ?', [$room['id']]);
        $this->db->executeStatement(
            'UPDATE ' . self::ROOMS . ' SET generation = generation + 1, last_sequence = -1, last_save_sequence = 0,'
            . ' stored_bytes = 0, state = "open", grace_end = NULL WHERE id = ?',
            [$room['id']]
        );
    }

    /** Appends one envelope at the next sequence. The room must be locked. */
    private function append(
        array $room,
        string $kind,
        array $token,
        string $payload,
        ?array $meta = null,
        ?string $save_key = null
    ): int {
        // Read again: a save appends several envelopes under the same lock.
        $sequence = 1 + (int) $this->db->fetchOne(
            'SELECT last_sequence FROM ' . self::ROOMS . ' WHERE id = ?',
            [$room['id']]
        );
        $this->db->executeStatement(
            'INSERT INTO ' . self::ENVELOPES
            . ' (rooms_id, generation, sequence, kind, owner, payload, meta, save_key) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $room['id'], $room['generation'], $sequence, $kind, $token['user'] . ':' . $token['tab'], $payload,
                $meta === null ? null : json_encode($meta), $save_key,
            ]
        );
        $this->db->executeStatement(
            'UPDATE ' . self::ROOMS . ' SET last_sequence = ?, stored_bytes = stored_bytes + ? WHERE id = ?',
            [$sequence, strlen($payload), $room['id']]
        );
        return $sequence;
    }

    private function lockRoom(array $token): array
    {
        $room = $this->db->fetchAssociative('SELECT * FROM ' . self::ROOMS . ' WHERE id = ? FOR UPDATE', [$token['room']]);
        if ($room === false) {
            throw new RuntimeException('Room not found');
        }
        return $room;
    }

    private function lockRoomOfArticle(int $article_id): array
    {
        $room = $this->db->fetchAssociative(
            'SELECT * FROM ' . self::ROOMS . ' WHERE knowbaseitems_id = ? FOR UPDATE',
            [$article_id]
        );
        if ($room === false) {
            throw new RuntimeException('Room not found');
        }
        return $room;
    }

    private function checkGeneration(array $token, array $room): ?array
    {
        return (int) $room['generation'] === $token['generation']
            ? null
            : $this->error('GENERATION_CHANGED', false, $room);
    }

    private function metadata(array $room): array
    {
        return [
            'generation' => (int) $room['generation'],
            'last_sequence' => (int) $room['last_sequence'],
            'last_save_sequence' => (int) $room['last_save_sequence'],
            'room_content_version' => (int) $room['room_content_version'],
            'state' => $room['state'],
        ];
    }

    private function error(string $code, bool $retry, array $room): array
    {
        return [
            'ok' => false,
            'code' => $code,
            'retry' => $retry,
            'generation' => (int) $room['generation'],
            'last_sequence' => (int) $room['last_sequence'],
        ];
    }

    private function failIf(string $write): void
    {
        $this->step($write);
        if ($this->fail_after === $write) {
            throw new InjectedFailure("Injected failure after the $write write");
        }
    }

    private function step(string $name): void
    {
        if ($this->on_step !== null) {
            ($this->on_step)($name);
        }
    }

    /**
     * Runs the callable in one transaction. Any error result or exception rolls everything back.
     */
    private function transaction(callable $callable): mixed
    {
        global $DB;
        $DB->beginTransaction();
        try {
            $result = $callable();
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
        if (is_array($result) && ($result['ok'] ?? true) === false) {
            $DB->rollBack();
        } else {
            $DB->commit();
        }
        return $result;
    }
}
