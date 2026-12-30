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

namespace Glpi\Tests\Knowbase\Collaboration;

use RuntimeException;
use Symfony\Component\BrowserKit\HttpBrowser;

use function Safe\file_get_contents;
use function Safe\preg_match;

/**
 * Measures a running GLPI instance: response times of real HTTP requests, load of the machine
 * and number of database queries.
 *
 * The figures describe the machine they were taken on, which is why a run must name it. The
 * machine load is read from `/proc` and the queries from the database server counters: both are
 * only meaningful when the harness runs on the server it measures and nothing else uses it.
 */
final class PerformanceRun
{
    private HttpBrowser $browser;

    public function __construct(
        private readonly string $base_url,
        private readonly string $hardware_name,
    ) {
        $this->browser = new HttpBrowser();
    }

    public function logIn(string $login, string $password): void
    {
        $crawler = $this->browser->request('GET', $this->base_url . '/index.php');
        $form = $crawler->selectButton('submit')->form();
        $form[(string) $crawler->filter('#login_name')->attr('name')] = $login;
        $form[(string) $crawler->filter('input[type=password]')->attr('name')] = $password;
        $crawler = $this->browser->submit($form);

        if ($crawler->filter('#login_name')->count() > 0) {
            throw new RuntimeException('Unable to log in on the measured instance.');
        }
    }

    /**
     * Requests a page a number of times, one request after the other.
     *
     * @return array{requests: int, latency_ms: array<string, float>, server: array<string, float|string|null>, database: array<string, float|string>}
     */
    public function measurePage(string $path, int $requests): array
    {
        // Not measured: the first request pays for caches that the others reuse.
        $this->get($path);

        $cpu_before = $this->cpuTicks();
        $queries_before = $this->queryCount();

        $durations = [];
        for ($i = 0; $i < $requests; $i++) {
            $start = hrtime(true);
            $this->get($path);
            $durations[] = (hrtime(true) - $start) / 1e6;
        }

        // The counter itself is read with one query, which is not part of the page.
        $queries = $this->queryCount() - $queries_before - 1;
        $cpu_after = $this->cpuTicks();

        sort($durations);

        return [
            'requests'   => $requests,
            'latency_ms' => [
                'p50'  => $this->percentile($durations, 50),
                'p95'  => $this->percentile($durations, 95),
                'max'  => round(end($durations), 1),
                'mean' => round(array_sum($durations) / $requests, 1),
            ],
            'server'     => [
                'cpu_busy_percent' => $cpu_before === null || $cpu_after === null
                    ? null
                    : round(100 * ($cpu_after['busy'] - $cpu_before['busy']) / max(1, $cpu_after['total'] - $cpu_before['total']), 1),
                'memory_used_mb'   => $this->memoryUsedMb(),
                'source'           => 'machine running the harness (/proc)',
            ],
            'database'   => [
                'queries_per_request' => round($queries / $requests, 1),
                'source'              => 'server-wide counter: exact only on an otherwise idle database',
            ],
        ];
    }

    /**
     * @return array<string, int|string|null>
     */
    public function hardware(): array
    {
        global $DB;

        $cpu = is_readable('/proc/cpuinfo') ? file_get_contents('/proc/cpuinfo') : '';
        $model = preg_match('/^model name\s*:\s*(.+)$/m', $cpu, $matches) === 1 ? trim($matches[1]) : null;

        return [
            'name'      => $this->hardware_name,
            'cpu_model' => $model,
            'cpu_cores' => $cpu === '' ? null : substr_count($cpu, "\nprocessor") + (str_starts_with($cpu, 'processor') ? 1 : 0),
            'memory_mb' => $this->meminfo('MemTotal'),
            'os'        => php_uname('s') . ' ' . php_uname('r'),
            'php'       => PHP_VERSION,
            'database'  => $DB->getVersion(),
        ];
    }

    private function get(string $path): void
    {
        $this->browser->request('GET', $this->base_url . $path);
        $status = $this->browser->getInternalResponse()->getStatusCode();
        if ($status !== 200) {
            throw new RuntimeException("The measured page answered HTTP $status.");
        }
    }

    /**
     * @param list<float> $sorted
     */
    private function percentile(array $sorted, int $percent): float
    {
        return round($sorted[(int) max(0, ceil($percent / 100 * count($sorted)) - 1)], 1);
    }

    /**
     * @return array{busy: int, total: int}|null
     */
    private function cpuTicks(): ?array
    {
        if (!is_readable('/proc/stat')) {
            return null;
        }
        $fields = preg_split('/\s+/', trim(explode("\n", file_get_contents('/proc/stat'))[0]));
        $ticks = array_map(intval(...), array_slice($fields === false ? [] : $fields, 1));
        $total = array_sum($ticks);
        // Fourth and fifth values: idle and waiting for input/output.
        $idle = ($ticks[3] ?? 0) + ($ticks[4] ?? 0);

        return ['busy' => $total - $idle, 'total' => $total];
    }

    private function memoryUsedMb(): ?int
    {
        $total = $this->meminfo('MemTotal');
        $available = $this->meminfo('MemAvailable');

        return $total === null || $available === null ? null : $total - $available;
    }

    private function meminfo(string $key): ?int
    {
        if (!is_readable('/proc/meminfo')) {
            return null;
        }

        return preg_match('/^' . $key . ':\s+(\d+) kB$/m', file_get_contents('/proc/meminfo'), $matches) === 1
            ? intdiv((int) $matches[1], 1024)
            : null;
    }

    private function queryCount(): int
    {
        global $DB;

        $status = $DB->getConnection()->fetchAssociative("SHOW GLOBAL STATUS LIKE 'Questions'");

        return (int) ($status['Value'] ?? 0);
    }
}
