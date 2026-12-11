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

namespace Glpi\Marketplace\Api;

use Glpi\Locale\LanguageRegistry;
use Glpi\Toolbox\HttpClient;
use GLPINetwork;
use Safe\Exceptions\JsonException;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

use function Safe\fopen;
use function Safe\fwrite;
use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\session_write_close;

class Plugins
{
    protected HttpClient $httpClient;

    protected bool $last_request_failed = false;

    public const COL_PAGE    = 200;

    /**
     * Max request attempts on READ operations.
     *
     * @var int
     */
    protected const MAX_REQUEST_ATTEMPTS = 3;

    /**
     * Flag that indicates that plugin list is truncated (due to an errored response from marketplace API).
     *
     */
    protected bool $is_list_truncated = false;

    /** @var ?array */
    public static ?array $plugins = null;

    public function __construct()
    {
        $this->httpClient = new HttpClient(
            context: GLPINetwork::class,
            options: [
                'base_uri' => GLPI_MARKETPLACE_PLUGINS_API_URI,
            ]
        );
    }


    /**
     * Send a http request to services api
     * using the base url set in constructor and the current endpoint
     *
     * @param string $endpoint which resource whe need to query
     * @param array $options array of options for guzzle lib
     * @param Request::METHOD_* $method GET/POST, etc
     *
     * @return ResponseInterface|false
     */
    private function request(
        string $endpoint = '',
        array $options = [],
        string $method = 'GET'
    ) {
        if (!GLPINetwork::isRegistered()) {
            return false;
        }

        // Given headers replace the default ones, a merge would turn a duplicated header into a list of values.
        $options['headers'] = array_replace(
            [
                'Accept'             => 'application/json',
                'User-Agent'         => GLPINetwork::getGlpiUserAgent(),
                'X-Registration-Key' => GLPINetwork::getRegistrationKey(),
                'X-Glpi-Network-Uid' => GLPINetwork::getGlpiNetworkUid(),
            ],
            $options['headers'] ?? []
        );

        try {
            $response = $this->httpClient->request($method, $endpoint, $options);
            $this->last_request_failed = false;
        } catch (ExceptionInterface $e) {
            global $PHPLOGGER;
            $PHPLOGGER->error(
                "Plugins API error: {$e->getMessage()}",
                ['exception' => $e]
            );

            $this->last_request_failed = true;
            return false;
        }

        return $response;
    }


    /**
     * Send an http request on an endpoint accepting paginated queries
     *
     * @param string $endpoint which resource whe need to query
     * @param array $options array of options for guzzle lib
     * @param Request::METHOD_* $method GET/POST, etc
     *
     * @return array full collection
     */
    private function getPaginatedCollection(
        string $endpoint = '',
        array $options = [],
        string $method = 'GET'
    ): array {
        $collection = [];

        $i          = 0;
        $attempt_no = 1;

        do {
            $request_options = array_merge_recursive([
                'headers' => [
                    'X-Range' => ($i * self::COL_PAGE) . "-" . (($i + 1) * self::COL_PAGE - 1),
                ],
            ], $options);
            $response = $this->request($endpoint, $request_options, $method);

            try {
                $current = $response !== false ? json_decode($response->getContent(), true) : null;
            } catch (ExceptionInterface|JsonException $e) {
                global $PHPLOGGER;
                $PHPLOGGER->error(
                    "Plugins API error: {$e->getMessage()}",
                    ['exception' => $e]
                );
                $current = null;
            }

            if (!is_array($current)) {
                // retry on error or unexpected response
                $attempt_no++;
                continue;
            }

            if (count($current) === 0) {
                break; // Last page reached
            }

            $collection = array_merge($collection, $current);
            $i++;
            $attempt_no = 1;
        } while ($attempt_no <= self::MAX_REQUEST_ATTEMPTS);

        if ($attempt_no > self::MAX_REQUEST_ATTEMPTS) {
            // Retries exhausted before the last page, the collection is incomplete
            $this->last_request_failed = true;
        }

        return $collection;
    }


    /**
     * Return the full list of available plugins on services API
     *
     * @param bool   $force_refresh if false, we will return results stored in local cache
     * @param string $tag_filter filter the plugin list by given tag
     * @param string $string_filter filter the plugin list by given string
     * @param string $sort sort-alpha-asc|sort-alpha-desc|sort-dl|sort-update|sort-added|sort-note
     *
     * @return array collection of plugins
     */
    public function getAllPlugins(
        bool $force_refresh = false,
        string $tag_filter = "",
        string $string_filter = "",
        string $sort = 'sort-alpha-asc'
    ) {
        global $GLPI_CACHE;

        $cache_key = self::getCacheKey('marketplace_all_plugins');

        if (self::$plugins === null) {
            $plugins_colct = !$force_refresh
                ? $GLPI_CACHE->get($cache_key, null)
                : null;

            if ($plugins_colct === null) {
                $plugins = $this->getPaginatedCollection('plugins');
                $this->is_list_truncated = $this->last_request_failed;

                // replace keys indexes by system names
                $plugins_keys  = array_column($plugins, 'key');
                $plugins_colct = array_combine($plugins_keys, $plugins);

                foreach ($plugins_colct as &$plugin) {
                    usort(
                        $plugin['versions'],
                        fn($a, $b) => version_compare($a['num'], $b['num'])
                    );
                }

                if ($this->last_request_failed === false) {
                    // Cache result only if self::getPaginatedCollection() did not returned an incomplete result due to an error
                    $GLPI_CACHE->set($cache_key, $plugins_colct, HOUR_TIMESTAMP);
                }
            }

            // Filter versions.
            // Done after caching process to be able to handle change of "GLPI_MARKETPLACE_PRERELEASES"
            // without having to purge the cache manually.
            foreach ($plugins_colct as &$plugin) {
                if (!GLPI_MARKETPLACE_PRERELEASES) {
                    $plugin['versions'] = array_filter($plugin['versions'], fn($version) => !isset($version['stability']) || $version['stability'] === "stable");
                }

                if (count($plugin['versions']) === 0) {
                    continue;
                }

                $higher_version = end($plugin['versions']);
                if (is_array($higher_version)) {
                    $plugin['installation_url'] = $higher_version['download_url'];
                    $plugin['version'] = $higher_version['num'];
                }
            }
            self::$plugins = $plugins_colct;
        } else {
            $plugins_colct = self::$plugins;
        }

        if ($tag_filter !== '') {
            $tagged_plugins = array_column($this->getPluginsForTag($tag_filter), 'key');
            if ($this->last_request_failed) {
                $this->is_list_truncated = true;
            }
            $plugins_colct  = array_intersect_key($plugins_colct, array_flip($tagged_plugins));
        }

        if ($string_filter !== '') {
            $plugins_colct = array_filter($plugins_colct, fn($plugin) => str_contains(strtolower(json_encode($plugin)), strtolower($string_filter)));
        }

        // manage sorting of collection
        uasort($plugins_colct, function ($plugin1, $plugin2) use ($sort) {
            switch ($sort) {
                case "sort-alpha-asc":
                    return strnatcasecmp($plugin1['name'], $plugin2['name']);
                case "sort-alpha-desc":
                    return strnatcasecmp($plugin2['name'], $plugin1['name']);
                case "sort-dl":
                    return strnatcmp($plugin2['download_count'], $plugin1['download_count']);
                case "sort-update":
                    return strnatcmp($plugin2['date_updated'], $plugin1['date_updated']);
                case "sort-added":
                    return strnatcmp($plugin2['date_added'], $plugin1['date_added']);
                case "sort-note":
                    return strnatcmp($plugin2['note'], $plugin1['note']);
            }
        });

        return $plugins_colct;
    }

    /**
     * Return the highest stable and pre-release versions of each marketplace plugin that are compatible with the given GLPI version.
     *
     * @param string $glpi_version GLPI version announced to the marketplace, which only returns compatible versions
     *
     * @return array<string, array{stable: string, prerelease: string, prerelease_stability: string}>|null
     *         Versions indexed by plugin key, empty strings when none, null when the list could not be fully retrieved
     */
    public function getHighestVersionsForGlpiVersion(string $glpi_version): ?array
    {
        global $GLPI_CACHE;

        $cache_key = self::getCacheKey('marketplace_versions_for_glpi_' . $glpi_version);
        $versions  = $GLPI_CACHE->get($cache_key);

        if ($versions === null) {
            $plugins = $this->getPaginatedCollection(
                'plugins',
                ['headers' => ['User-Agent' => GLPINetwork::getGlpiUserAgent($glpi_version)]]
            );
            if ($this->last_request_failed || $plugins === []) {
                return null;
            }

            $versions = self::extractHighestVersions($plugins);
            $GLPI_CACHE->set($cache_key, $versions, HOUR_TIMESTAMP);
        }

        return $versions;
    }

    /**
     * @param array<int, array{key: string, versions?: array<int, array{num: string, stability?: string}>}> $plugins Plugins as returned by the marketplace API
     *
     * @return array<string, array{stable: string, prerelease: string, prerelease_stability: string}>
     *         Highest stable and pre-release versions indexed by plugin key, empty strings when none
     */
    public static function extractHighestVersions(array $plugins): array
    {
        $highest = static function (array $versions): array {
            usort($versions, fn($a, $b) => version_compare($b['num'], $a['num']));
            return $versions[0] ?? ['num' => '', 'stability' => ''];
        };
        $is_stable = static fn(array $version): bool => ($version['stability'] ?? 'stable') === 'stable';

        $versions = [];
        foreach ($plugins as $plugin) {
            $stable     = $highest(array_filter($plugin['versions'] ?? [], $is_stable));
            $prerelease = $highest(array_filter($plugin['versions'] ?? [], fn($version) => !$is_stable($version)));
            $versions[$plugin['key']] = [
                'stable'               => $stable['num'],
                'prerelease'           => $prerelease['num'],
                'prerelease_stability' => $prerelease['stability'] ?? '',
            ];
        }

        return $versions;
    }


    /**
     * Return plugins list for the given page
     *
     * @param bool   $force_refresh if false, we will return results stored in local cache
     * @param string $tag_filter filter the plugin list by given tag
     * @param string $string_filter filter the plugin list by given string
     * @param int    $page which page to query
     * @param int    $nb_per_page how many per page we want
     * @param string $sort sort-alpha-asc|sort-alpha-desc|sort-dl|sort-update|sort-added|sort-note
     * @param int    $total Total count of plugin found with given filters
     *
     * @return array full collection
     */
    public function getPaginatedPlugins(
        bool $force_refresh = false,
        string $tag_filter = "",
        string $string_filter = "",
        int $page = 1,
        int $nb_per_page = 15,
        string $sort = 'sort-alpha-asc',
        int &$total = 0
    ) {
        $plugins = $this->getAllPlugins($force_refresh, $tag_filter, $string_filter, $sort);

        $total = count($plugins);

        $plugins_page = array_splice($plugins, max($page - 1, 0) * $nb_per_page, $nb_per_page);
        return $plugins_page;
    }


    /**
     * return the number of available plugins in distant API
     *
     * @param string $tag_filter filter the plugin list by given tag
     *
     * @return int number of plugins
     */
    public function getNbPlugins(string $tag_filter = "")
    {
        $plugins = $this->getAllPlugins(false, $tag_filter);

        return count($plugins);
    }


    /**
     * Get a single plugin array
     *
     * @param string $key plugin system name
     * @param bool $force_refresh if false, we will return results stored in local cache
     *
     * @return array plugin data
     */
    public function getPlugin(string $key = "", bool $force_refresh = false): array
    {
        $plugins_list = $this->getAllPlugins($force_refresh);

        return $plugins_list[$key] ?? [];
    }


    /**
     * Inform plugins API that a plugin (by its key) has been downloaded
     * and the download counter must be incremented
     *
     * @param string $key      plugin system key
     * @param string $version  plugin version
     *
     * @return void we don't wait for a response, this a fire and forget request
     */
    public function incrementPluginDownload(string $key, string $version)
    {
        $this->request(
            "plugin/{$key}/download/{$version}",
            [
                'max_redirects' => 0, // Prevent follow redirects to download page sent by Plugins API
            ]
        );
    }


    /**
     * Get top list of tags for current session language
     *
     * @return array top tags
     */
    public function getTopTags(): array
    {
        $response  = $this->request('tags/top', [
            'headers' => [
                'X-Lang' => LanguageRegistry::get(Session::getLanguage())->getRegionlessCode(),
            ],
        ]);

        if ($response === false) {
            return [];
        }

        $toptags   = json_decode($response->getContent(), true);

        return $toptags;
    }


    /**
     * get a plugins collection for the given tag
     *
     * @param string $tag to filter plugins
     * @param bool $force_refresh if false, we will return results stored in local cache
     *
     * @return array filtered plugin collection
     */
    public function getPluginsForTag(string $tag = "", bool $force_refresh = false): array
    {
        global $GLPI_CACHE;

        $cache_key = self::getCacheKey("marketplace_tag_$tag");

        $plugins_colct = !$force_refresh ? $GLPI_CACHE->get($cache_key, []) : [];

        if (!count($plugins_colct)) {
            $plugins_colct = $this->getPaginatedCollection("tags/{$tag}/plugin");

            if ($this->last_request_failed === false) {
                // Cache result only if self::getPaginatedCollection() did not returned an incomplete result due to an error
                $GLPI_CACHE->set($cache_key, $plugins_colct, HOUR_TIMESTAMP);
            }
        }

        return $plugins_colct;
    }


    /**
     * Download plugin archive and follow progress with a session var `marketplace_dl_progress`
     *
     * @param string $url where is the plugin
     * @param string $dest  where we store it
     * @param string $plugin_key plugin system name
     *
     * @return bool
     */
    public function downloadArchive(string $url, string $dest, string $plugin_key, bool $track_progress = true): bool
    {
        if ($track_progress) {
            if (!isset($_SESSION['marketplace_dl_progress'])) {
                $_SESSION['marketplace_dl_progress'] = [];
            }
            $_SESSION['marketplace_dl_progress'][$plugin_key] = 0;
        }

        if (PHP_SAPI !== 'cli') {
            // close session to permits polling of progress by frontend
            session_write_close();
        }

        $options = [
            'headers'  => [
                'Accept' => '*/*',
            ],
        ];
        if ($track_progress) {
            // track download progress
            $options['on_progress'] = function ($downloadedBytes, $downloadTotal) use ($plugin_key) {
                if (PHP_SAPI !== 'cli') {
                    // Prevent "net::ERR_RESPONSE_HEADERS_TOO_BIG" error
                    // Each time Session::start() is called, PHP add a 'Set-Cookie' header,
                    // so if a plugin takes more than a few seconds to be downloaded, PHP will set too many
                    // 'Set-Cookie' headers and response will not be accepted by browser.
                    // We can remove the 'Set-Cookie' here as it will be put back on next instruction (Session::start()).
                    header_remove('Set-Cookie');

                    // restart session to store percentage of download for this plugin
                    Session::start();
                }

                // calculate percent based on the size and store it in session
                $percent = 0;
                if ($downloadTotal > 0) {
                    $percent = round($downloadedBytes * 100 / $downloadTotal);
                }
                $_SESSION['marketplace_dl_progress'][$plugin_key] = $percent;

                if (PHP_SAPI !== 'cli') {
                    // reclose session to avoid blocking ajax requests
                    session_write_close();
                }
            };
        }

        $response = $this->request($url, $options);

        if (PHP_SAPI !== 'cli') {
            // restart session to permits write of vars
            // (later, we also may have some addMessageAfterRedirect to provider errors to user)
            Session::start();
        }

        if ($track_progress) {
            // force finish of download (to avoid keeping js loop in case of errors)
            $_SESSION['marketplace_dl_progress'][$plugin_key] = 100;
        }

        if ($response === false || $response->getStatusCode() !== 200) {
            return false;
        }

        $file = fopen($dest, 'w');
        foreach ($this->httpClient->stream($response) as $chunk) {
            fwrite($file, $chunk->getContent());
        }

        return true;
    }

    /**
     * Indicates whether the plugin list is truncated, mostly due to a marketplace API server unavailability.
     *
     * @return bool
     */
    public function isListTruncated(): bool
    {
        return $this->is_list_truncated;
    }

    private static function getCacheKey(string $item_key): string
    {
        return $item_key . '_' . GLPINetwork::getRegistrationKey();
    }
}
