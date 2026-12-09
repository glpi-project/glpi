<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @copyright 2003-2014 by the INDEPNET Development Team.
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

namespace Glpi\Debug;

use Session;
use Throwable;
use Toolbox;

use function Safe\gzdecode;
use function Safe\gzencode;
use function Safe\json_decode;
use function Safe\json_encode;

final class Profile
{
    /**
     * Maximum length, in bytes, of a bound value kept for debug display.
     */
    private const MAX_PARAM_LENGTH = 2048;

    private string $id;

    private ?string $parent_id;

    /**
     * @var bool If true, the profile is loaded from an old request so current debug info should not be accessible from this profile
     */
    private bool $is_readonly = false;

    /**
     * @var array|null Debug info for this profile. This is only set for loaded/readonly profiles.
     */
    private ?array $debug_info = null;

    private array $additional_info = [];

    private static ?self $current = null;

    private bool $disabled = false;

    public function __construct(string $id, ?string $parent_id)
    {
        $this->id = $id;
        $this->parent_id = $parent_id;
        // Register a shutdown function to save the profile
        register_shutdown_function(function (): void {
            // Stop all profiler timers (should just be the main php_request one unless something died)
            Profiler::getInstance()->stopAll();
            $this->save();
        });
    }

    public static function getCurrent(): self
    {
        if (self::$current === null) {
            $id = $_SERVER['HTTP_X_GLPI_AJAX_ID'] ?? bin2hex(random_bytes(8));
            $parent_id = $_SERVER['HTTP_X_GLPI_AJAX_PARENT_ID'] ?? null;
            self::$current = new self($id, $parent_id);
        }
        return self::$current;
    }

    /**
     * Stops the collection of new debug data.
     * This does not clear any existing data or prevent the existing data from being saved.
     * @return void
     */
    public function disable(): void
    {
        $this->disabled = true;
    }

    /**
     * Re-enables the collection of new debug data.
     * @return void
     */
    public function enable(): void
    {
        $this->disabled = false;
    }

    public static function pull(string $id): ?self
    {
        if (!isset($_SESSION['debug_profiles'][$id])) {
            return null;
        }

        try {
            $profile_data = json_decode(gzdecode($_SESSION['debug_profiles'][$id]), true, 512, JSON_THROW_ON_ERROR);
            $profile = new self($profile_data['id'], $profile_data['parent_id']);
            $profile->is_readonly = true;
            $profile->debug_info = $profile_data;

            unset($_SESSION['debug_profiles'][$id]);

            return $profile;
        } catch (Throwable $e) {
            return null;
        }
    }

    public function getID(): string
    {
        return $this->id;
    }

    public function getParentID(): ?string
    {
        return $this->parent_id;
    }

    /**
     * @param string $widget
     * @param mixed $data
     *
     * @return void
     */
    public function setData(string $widget, $data)
    {
        if ($this->disabled) {
            return;
        }
        if (!array_key_exists($widget, $this->additional_info)) {
            $this->additional_info[$widget] = [];
        }
        $this->additional_info[$widget][] = $data;
    }

    /**
     * Make a bound value safe to JSON encode.
     *
     * The whole debug info is JSON encoded, and a single value that is not valid UTF-8 makes
     * that encoding fail: the AJAX endpoint throws, and the toolbar bootstrap in the page
     * emits broken JavaScript. Since the client cannot recover from a failed encoding, binary
     * and oversized values are replaced here, before they are stored.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    private function sanitizeBoundValue(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            return sprintf('<binary: %d bytes>', strlen($value));
        }
        if (strlen($value) > self::MAX_PARAM_LENGTH) {
            return mb_strcut($value, 0, self::MAX_PARAM_LENGTH)
                . sprintf('… <truncated, %d bytes>', strlen($value));
        }
        return $value;
    }

    /**
     * @param string $query
     * @param ?array<int|string, mixed> $params
     * @param float $time
     * @param int $rows
     * @param string $errors
     * @param string $warnings
     *
     * @return ?int Number of the registered query, null if the profile is disabled
     */
    public function addSQLQueryData(string $query, ?array $params, float $time, int $rows = 0, string $errors = '', string $warnings = ''): ?int
    {
        global $DB;

        if ($this->disabled) {
            return null;
        }
        if (!array_key_exists('sql', $this->additional_info)) {
            $this->additional_info['sql'] = [
                'queries' => [],
            ];
        }

        //interpolate from the sanitized values, so that a binary value cannot make the whole
        //debug info unencodable while still leaving the query readable
        if ($params !== null) {
            $params = array_map($this->sanitizeBoundValue(...), $params);
        }

        $next_num = count($this->additional_info['sql']['queries'] ?? []);
        $this->additional_info['sql']['queries'][] = [
            'num' => $next_num,
            'query' => $DB->interpolateParams($query, $params),
            'raw_query' => $query,
            'params' => $params,
            'time' => $time,
            'rows' => $rows,
            'errors' => $errors,
            'warnings' => $warnings,
        ];

        return $next_num;
    }

    /**
     * Add warnings to a SQL query that was registered using self::addSQLQueryData().
     *
     * @param int $num Number of the query, as returned by self::addSQLQueryData()
     * @param string $warnings
     *
     * @return void
     */
    public function addSQLQueryWarnings(int $num, string $warnings): void
    {
        if ($this->disabled || !isset($this->additional_info['sql']['queries'][$num])) {
            return;
        }

        $query_warnings = &$this->additional_info['sql']['queries'][$num]['warnings'];
        $query_warnings = trim($query_warnings . "\n" . $warnings);
    }

    public function getDebugInfo(): array
    {
        if ($this->is_readonly) {
            return $this->debug_info;
        }

        $execution_time = -1;
        if (isset($this->additional_info['profiler'])) {
            $main_section = array_values(array_filter($this->additional_info['profiler'], static fn(array $section): bool => $section['category'] === Profiler::CATEGORY_CORE && $section['name'] === 'php_request'));
            if (count($main_section)) {
                $execution_time = $main_section[0]['end'] - $main_section[0]['start'];
            }
        }

        /**
         * Each top-level key corresponds to a debug toolbar widget id
         */
        $debug_info = [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'server_performance' => [
                'execution_time' => (float) $execution_time,
                'memory_usage' => memory_get_usage(),
                'memory_peak' => memory_get_peak_usage(),
                'memory_limit' => Toolbox::getMemoryLimit(),
            ],
            'sql' => [
                'queries' => [],
            ],
            'globals' => [],
        ];

        if ($this->parent_id === null) {
            // We only need these for top-level requests. For AJAX, this data is already known by the client.
            $debug_info['globals']['get'] = $_GET;
            $debug_info['globals']['post'] = $_POST;
        }
        $session = $_SESSION ?? [];
        unset($session['debug_profiles']);
        $debug_info['globals']['session'] = $session;
        $debug_info['globals']['server'] = $_SERVER;

        foreach ($this->additional_info as $widget => $data) {
            if (!array_key_exists($widget, $debug_info)) {
                $debug_info[$widget] = $data;
            } else {
                $debug_info[$widget] = array_merge($debug_info[$widget], $data);
            }
        }

        return $debug_info;
    }

    public function save(): void
    {
        if (($_SESSION['glpi_use_mode'] ?? null) !== Session::DEBUG_MODE) {
            // Don't save debug info for non-debug requests
            return;
        }
        if (isAPI() || isCommandLine()) {
            // No saving debug info for API or CLI requests
            return;
        }
        if ($this->is_readonly) {
            return;
        }
        if ($this->parent_id === null) {
            // Don't save top-level requests. The data is sent in the response in a script tag when the bar is initialized.
            return;
        }

        $info = $this->getDebugInfo();

        try {
            $json = json_encode($info, JSON_THROW_ON_ERROR);
            $gz = gzencode($json, 9);
            $_SESSION['debug_profiles'][$this->id] = $gz;
        } catch (Throwable $e) {
            // Ignore
        }
    }
}
