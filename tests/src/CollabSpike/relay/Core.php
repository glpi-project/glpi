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

namespace Glpi\Tests\CollabSpike\Relay;

use Glpi\Tests\CollabSpike\Token;
use PDO;
use PDOException;

/**
 * P0.5 spike: resident relay, the part that does not depend on the library.
 *
 * It does not load GLPI. It knows a key file, two tables and a protocol version. It delivers
 * the envelopes of the rooms that have connected clients, and nothing else: Push and Save stay
 * on the normal PHP path.
 */
final class Core
{
    public const PROTOCOL = 1;
    public const PAGE = 5000;
    public const MAX_CLIENTS = 2000;
    public const MAX_CLIENTS_PER_ROOM = 100;
    public const MAX_CLIENTS_PER_USER_AND_ROOM = 5;
    /** A client whose connection stays full that long is disconnected. */
    public const SLOW_CLIENT_DELAY = 2.0;
    public const KEEP_ALIVE = 10.0;

    /** @var array<int, array{room: int, generation: int, after: int, user: int, expires: int, send: callable, close: callable, is_full: callable, full_since: ?float, last_write: float}> */
    private array $clients = [];
    private int $next_id = 1;
    private ?PDO $db = null;
    private array $stats = [
        'ticks' => 0, 'queries' => 0, 'delivered' => 0, 'bytes' => 0, 'dropped_slow' => 0, 'expired' => 0,
        'refused' => 0, 'db_errors' => 0, 'tick_ms_max' => 0.0, 'accepted' => 0,
    ];

    public function __construct(
        private readonly Token $token,
        private readonly string $dsn,
        private readonly string $user,
        private readonly string $password,
    ) {}

    public static function fromEnvironment(): self
    {
        return new self(
            Token::fromKeyFile(getenv('COLLAB_KEY_FILE')),
            getenv('COLLAB_DB_DSN'),
            getenv('COLLAB_DB_USER'),
            getenv('COLLAB_DB_PASSWORD'),
        );
    }

    public static function interval(): float
    {
        return (float) (getenv('COLLAB_DISCOVERY_INTERVAL') ?: 0.05);
    }

    /**
     * A browser asks for the stream of a room.
     *
     * @param array<string, string> $query article, language, room, tab, after
     * @param callable(string): bool $send false when the connection is full
     * @param callable(): bool $is_full whether the connection is still full
     * @return array{status: int, id?: int, body?: string}
     */
    public function open(?string $token, array $query, callable $send, callable $close, callable $is_full): array
    {
        $refuse = function (int $status, string $code): array {
            $this->stats['refused']++;
            return ['status' => $status, 'body' => json_encode(['code' => $code])];
        };
        foreach (['article', 'room', 'after'] as $integer) {
            if (preg_match('/^-?\d{1,10}$/', $query[$integer] ?? '') !== 1) {
                return $refuse(400, 'BAD_REQUEST');
            }
        }
        $answer = $this->token->validate((string) $token, [
            'protocol' => self::PROTOCOL,
            'article' => (int) $query['article'],
            'language' => $query['language'] ?? '',
            'room' => (int) $query['room'],
            'tab' => $query['tab'] ?? '',
        ], microtime(true));
        if (!$answer['ok']) {
            return $refuse(401, $answer['code']);
        }
        $claims = $answer['claims'];
        $room = $claims['room'];
        $in_room = array_filter($this->clients, static fn(array $client): bool => $client['room'] === $room);
        $of_user = array_filter($in_room, static fn(array $client): bool => $client['user'] === $claims['uid']);
        if (
            count($this->clients) >= self::MAX_CLIENTS
            || count($in_room) >= self::MAX_CLIENTS_PER_ROOM
            || count($of_user) >= self::MAX_CLIENTS_PER_USER_AND_ROOM
        ) {
            return $refuse(429, 'TOO_MANY_CONNECTIONS');
        }
        $id = $this->next_id++;
        $this->clients[$id] = [
            'room' => $room,
            'generation' => $claims['gen'],
            'after' => (int) $query['after'],
            'user' => $claims['uid'],
            'expires' => $claims['exp'] + Token::LEEWAY,
            'send' => $send,
            'close' => $close,
            'is_full' => $is_full,
            'full_since' => null,
            'last_write' => microtime(true),
        ];
        $this->stats['accepted']++;
        return ['status' => 200, 'id' => $id];
    }

    /** The connection was closed by the browser or the network. */
    public function closed(int $id): void
    {
        unset($this->clients[$id]);
    }

    public function health(): string
    {
        return json_encode(['protocol' => self::PROTOCOL]);
    }

    public function stats(): string
    {
        return json_encode($this->stats + ['clients' => count($this->clients), 'memory' => memory_get_usage(true)]);
    }

    /** Called by the library at every discovery interval. */
    public function tick(): void
    {
        $start = microtime(true);
        $this->stats['ticks']++;
        foreach ($this->clients as $id => $client) {
            if ($client['expires'] <= $start) {
                $this->stats['expired']++;
                $this->end($id, 'token_expired');
            } elseif ($client['full_since'] !== null && !($client['is_full'])()) {
                // It caught up.
                $this->clients[$id]['full_since'] = null;
            } elseif ($client['full_since'] !== null && $start - $client['full_since'] > self::SLOW_CLIENT_DELAY) {
                $this->stats['dropped_slow']++;
                $this->end($id, null);
            } elseif ($start - $client['last_write'] > self::KEEP_ALIVE) {
                // A comment line: keeps proxies and the library from closing a quiet stream.
                $this->clients[$id]['last_write'] = $start;
                ($client['send'])(": keep-alive\n\n");
            }
        }
        if ($this->clients === []) {
            // Nobody is connected: no query at all.
            return;
        }
        try {
            $this->deliver();
        } catch (PDOException) {
            // The database is away: keep the streams, reconnect at the next tick.
            $this->stats['db_errors']++;
            $this->db = null;
        }
        $this->stats['tick_ms_max'] = max($this->stats['tick_ms_max'], round((microtime(true) - $start) * 1000, 2));
    }

    private function deliver(): void
    {
        $by_room = [];
        foreach ($this->clients as $id => $client) {
            $by_room[$client['room']][] = $id;
        }
        $marks = implode(',', array_fill(0, count($by_room), '?'));
        $rooms = $this->query("SELECT id, generation, last_sequence FROM glpi_spike_collab_rooms WHERE id IN ($marks)", array_keys($by_room));
        $rooms = array_column($rooms, null, 'id');

        foreach ($by_room as $room_id => $ids) {
            $room = $rooms[$room_id] ?? null;
            $min_after = PHP_INT_MAX;
            foreach ($ids as $index => $id) {
                if ($room === null || (int) $room['generation'] !== $this->clients[$id]['generation']) {
                    $this->end($id, 'generation_changed');
                    unset($ids[$index]);
                    continue;
                }
                $min_after = min($min_after, $this->clients[$id]['after']);
            }
            if ($ids === [] || (int) $room['last_sequence'] <= $min_after) {
                continue;
            }
            $envelopes = $this->query(
                'SELECT sequence, kind, payload FROM glpi_spike_collab_envelopes WHERE rooms_id = ? AND generation = ? AND sequence > ?'
                . ' ORDER BY sequence LIMIT ' . self::PAGE,
                [$room_id, $room['generation'], $min_after]
            );
            foreach ($envelopes as $envelope) {
                $event = 'id: ' . $envelope['sequence'] . "\nevent: " . $envelope['kind'] . "\ndata: " . base64_encode($envelope['payload']) . "\n\n";
                foreach ($ids as $id) {
                    if (!isset($this->clients[$id]) || (int) $envelope['sequence'] !== $this->clients[$id]['after'] + 1) {
                        // Already received, or a hole: never send out of order.
                        continue;
                    }
                    $this->clients[$id]['after']++;
                    $this->clients[$id]['last_write'] = microtime(true);
                    $this->stats['delivered']++;
                    $this->stats['bytes'] += strlen($event);
                    $accepted = ($this->clients[$id]['send'])($event);
                    if ($accepted) {
                        $this->clients[$id]['full_since'] = null;
                    } else {
                        $this->clients[$id]['full_since'] ??= microtime(true);
                    }
                }
            }
        }
    }

    private function end(int $id, ?string $event): void
    {
        $client = $this->clients[$id];
        unset($this->clients[$id]);
        if ($event !== null) {
            ($client['send'])("event: $event\ndata: \n\n");
        }
        ($client['close'])();
    }

    private function query(string $sql, array $parameters): array
    {
        $this->db ??= new PDO($this->dsn, $this->user, $this->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 2,
        ]);
        $this->stats['queries']++;
        $statement = $this->db->prepare($sql);
        $statement->execute(array_values($parameters));
        return $statement->fetchAll();
    }
}
