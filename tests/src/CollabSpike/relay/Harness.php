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

use Glpi\Tests\CollabSpike\Relay;
use Glpi\Tests\CollabSpike\Token;
use RuntimeException;

/**
 * P0.5 spike: starts a relay, opens rooms, connects stream clients and reads what they receive.
 * Runs inside the GLPI test environment; the relay it starts does not.
 */
final class Harness
{
    public const VENDOR = '/tmp/collab-relay/vendor';
    public const KEY_FILE = '/tmp/collab-relay/relay.key';

    /** @var resource|null */
    public $process = null;
    public int $port;
    /** Port and path prefix the stream clients use: the relay itself, or a reverse proxy in front of it. */
    public int $client_port;
    public string $client_prefix = '';
    /** @var array<int, array{socket: resource, buffer: string, after: int, room: int, received: int, gaps: int, duplicates: int, events: list<string>, open: bool, head: ?string}> */
    public array $clients = [];
    /** @var list<float> */
    public array $latencies = [];
    public Relay $relay;
    private Token $token;

    public function __construct(public readonly string $library, int $port = 9701)
    {
        $this->port = $port;
        $this->client_port = $port;
        $this->relay = new Relay();
        $this->relay->size_limit = PHP_INT_MAX;
        Token::writeKeyFile(self::KEY_FILE);
        $this->token = Token::fromGlpiKey();
    }

    public function start(float $interval = 0.05): void
    {
        global $DB;
        [$host, $port] = explode(':', $DB->dbhost) + [1 => '3306'];
        $environment = [
            'COLLAB_VENDOR' => self::VENDOR,
            'COLLAB_KEY_FILE' => self::KEY_FILE,
            'COLLAB_DB_DSN' => "mysql:host=$host;port=$port;dbname={$DB->dbdefault}",
            'COLLAB_DB_USER' => $DB->dbuser,
            'COLLAB_DB_PASSWORD' => rawurldecode($DB->dbpassword),
            'COLLAB_DISCOVERY_INTERVAL' => (string) $interval,
            'XDEBUG_MODE' => 'off',
            'PATH' => getenv('PATH'),
        ];
        $pipes = [];
        $this->process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'memory_limit=512M', __DIR__ . "/{$this->library}.php", (string) $this->port],
            [1 => ['file', "/tmp/collab-relay/{$this->library}.out", 'w'], 2 => ['file', "/tmp/collab-relay/{$this->library}.err", 'w']],
            $pipes,
            null,
            $environment
        );
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $code, $message, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(50_000);
        }
        throw new RuntimeException("Relay {$this->library} did not start: " . file_get_contents("/tmp/collab-relay/{$this->library}.err"));
    }

    public function stop(int $signal = SIGTERM): void
    {
        if ($this->process === null) {
            return;
        }
        foreach ($this->pids() as $pid) {
            posix_kill($pid, $signal);
        }
        proc_close($this->process);
        $this->process = null;
    }

    /** @return list<int> the relay process and its children */
    public function pids(): array
    {
        $root = proc_get_status($this->process)['pid'];
        $pids = [$root];
        foreach (glob('/proc/[0-9]*/stat') as $file) {
            $stat = @file_get_contents($file);
            if ($stat !== false && (int) explode(' ', substr($stat, strrpos($stat, ')') + 2))[1] === $root) {
                $pids[] = (int) basename(dirname($file));
            }
        }
        return $pids;
    }

    /** @return array{cpu_seconds: float, rss_mb: float} */
    public function usage(): array
    {
        $ticks = 0;
        $rss = 0;
        foreach ($this->pids() as $pid) {
            $stat = @file_get_contents("/proc/$pid/stat");
            if ($stat === false) {
                continue;
            }
            $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
            $ticks += (int) $fields[11] + (int) $fields[12];
            if (preg_match('/VmRSS:\s+(\d+)/', (string) @file_get_contents("/proc/$pid/status"), $match) === 1) {
                $rss += (int) $match[1];
            }
        }
        return ['cpu_seconds' => $ticks / 100, 'rss_mb' => round($rss / 1024, 1)];
    }

    public function stats(): array
    {
        return json_decode($this->get('/stats'), true);
    }

    public function get(string $path): string
    {
        $context = stream_context_create(['http' => ['timeout' => 3, 'protocol_version' => 1.0, 'header' => 'Connection: close']]);
        return (string) @file_get_contents("http://127.0.0.1:{$this->port}$path", false, $context);
    }

    /** Creates and seeds a room; returns the relay token of each editor (P0.3 prototype format). */
    public function room(int $article_id, int $editors, int $first_user = 100): array
    {
        $tokens = [];
        for ($i = 0; $i < $editors; $i++) {
            $tokens[] = $this->relay->join($article_id, $first_user + $i, "t$i")['token'];
        }
        $this->relay->seed($tokens[0], $this->relay->contentVersion($article_id), 'seed');
        return $tokens;
    }

    /** @param array{room: int, article: int, generation: int, user: int, tab: string} $editor */
    public function signedToken(array $editor, ?float $now = null, array $claims = []): string
    {
        return $this->token->issue($claims + [
            'v' => Core::PROTOCOL, 'uid' => $editor['user'], 'pid' => 4, 'eid' => 0, 'rec' => true, 'all' => false, 'sid' => 'spike',
            'art' => $editor['article'], 'lang' => '', 'room' => $editor['room'], 'gen' => $editor['generation'], 'tab' => $editor['tab'], 'scope' => 'edit',
        ], $now ?? microtime(true));
    }

    /** Opens a stream as a browser would. */
    public function connect(array $editor, int $after, ?string $token = null): int
    {
        $socket = stream_socket_client("tcp://127.0.0.1:{$this->client_port}", $code, $message, 2);
        if ($socket === false) {
            throw new RuntimeException("Cannot connect: $message");
        }
        $query = http_build_query(['article' => $editor['article'], 'language' => '', 'room' => $editor['room'], 'tab' => $editor['tab'], 'after' => $after]);
        fwrite($socket, "GET {$this->client_prefix}/stream?$query HTTP/1.0\r\nHost: localhost\r\nX-Glpi-Collab-Token: " . ($token ?? $this->signedToken($editor)) . "\r\n\r\n");
        stream_set_blocking($socket, false);
        $this->clients[] = ['socket' => $socket, 'buffer' => '', 'after' => $after, 'room' => $editor['room'], 'received' => 0, 'gaps' => 0, 'duplicates' => 0, 'events' => [], 'open' => true, 'head' => null];
        return array_key_last($this->clients);
    }

    public function disconnect(int $id): void
    {
        if ($this->clients[$id]['open']) {
            fclose($this->clients[$id]['socket']);
            $this->clients[$id]['open'] = false;
        }
    }

    /** Reads everything the clients receive until `$until`, or until `$stop` returns true. */
    public function read(float $until, ?callable $stop = null, array $skip = []): void
    {
        while (microtime(true) < $until) {
            $read = [];
            foreach ($this->clients as $id => $client) {
                if ($client['open'] && !in_array($id, $skip, true)) {
                    $read[$id] = $client['socket'];
                }
            }
            if ($read === []) {
                usleep(10_000);
                if ($stop !== null && $stop()) {
                    return;
                }
                continue;
            }
            $write = $except = null;
            if (stream_select($read, $write, $except, 0, 20_000) > 0) {
                $now = microtime(true);
                foreach ($read as $id => $socket) {
                    $chunk = fread($socket, 1 << 20);
                    if ($chunk === '' || $chunk === false) {
                        if (feof($socket)) {
                            fclose($socket);
                            $this->clients[$id]['open'] = false;
                        }
                        continue;
                    }
                    $this->parse($id, $chunk, $now);
                }
            }
            if ($stop !== null && $stop()) {
                return;
            }
        }
    }

    private function parse(int $id, string $chunk, float $now): void
    {
        $client = &$this->clients[$id];
        $client['buffer'] .= $chunk;
        if ($client['head'] === null) {
            $end = strpos($client['buffer'], "\r\n\r\n");
            if ($end === false) {
                return;
            }
            $client['head'] = substr($client['buffer'], 0, $end);
            $client['buffer'] = substr($client['buffer'], $end + 4);
        }
        while (($end = strpos($client['buffer'], "\n\n")) !== false) {
            $event = substr($client['buffer'], 0, $end);
            $client['buffer'] = substr($client['buffer'], $end + 2);
            if (preg_match('/^id: (\d+)\nevent: (\w+)\ndata: (.*)$/s', $event, $match) !== 1) {
                if (preg_match('/^event: (\w+)/', $event, $match) === 1) {
                    $client['events'][] = $match[1];
                }
                continue;
            }
            $sequence = (int) $match[1];
            if ($sequence <= $client['after']) {
                $client['duplicates']++;
                continue;
            }
            if ($sequence !== $client['after'] + 1) {
                $client['gaps']++;
            }
            $client['after'] = $sequence;
            $client['received']++;
            if ($match[2] === 'update') {
                $payload = base64_decode($match[3]);
                if (strlen($payload) >= 8) {
                    $sent = unpack('E', $payload)[1];
                    if ($sent > 1_000_000_000 && $sent <= $now + 1) {
                        $this->latencies[] = ($now - $sent) * 1000;
                    }
                }
            }
        }
    }

    /** @return array{p50: ?float, p95: ?float, max: ?float, count: int} */
    public function latency(): array
    {
        $values = $this->latencies;
        sort($values);
        $count = count($values);
        $at = static fn(float $share): ?float => $count ? round($values[min($count - 1, (int) floor($count * $share))], 1) : null;
        return ['p50' => $at(0.5), 'p95' => $at(0.95), 'max' => $at(1), 'count' => $count];
    }
}
