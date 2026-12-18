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

namespace tests\units\Glpi\Marketplace\Api;

use Glpi\Marketplace\Api\Plugins;
use Glpi\Tests\GLPITestCase;
use Glpi\Toolbox\HttpClient;
use GLPINetwork;
use PHPUnit\Framework\Attributes\DataProvider;
use Session;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class PluginsTest extends GLPITestCase
{
    public function testExtractHighestVersions(): void
    {
        $plugins = [
            ['key' => 'unordered', 'versions' => [
                ['num' => '1.10.0', 'stability' => 'stable'],
                ['num' => '1.9.0', 'stability' => 'stable'],
                ['num' => '1.2.0'],
            ]],
            ['key' => 'beta_only', 'versions' => [
                ['num' => '2.0.0-beta1', 'stability' => 'beta'],
                ['num' => '2.0.0-rc1', 'stability' => 'rc'],
            ]],
            ['key' => 'beta_newer', 'versions' => [
                ['num' => '3.0.0', 'stability' => 'stable'],
                ['num' => '3.1.0-alpha', 'stability' => 'alpha'],
            ]],
            ['key' => 'no_version', 'versions' => []],
            ['key' => 'no_versions_key'],
        ];

        $this->assertSame(
            [
                'unordered'       => ['stable' => '1.10.0', 'prerelease' => '', 'prerelease_stability' => ''],
                'beta_only'       => ['stable' => '', 'prerelease' => '2.0.0-rc1', 'prerelease_stability' => 'rc'],
                'beta_newer'      => ['stable' => '3.0.0', 'prerelease' => '3.1.0-alpha', 'prerelease_stability' => 'alpha'],
                'no_version'      => ['stable' => '', 'prerelease' => '', 'prerelease_stability' => ''],
                'no_versions_key' => ['stable' => '', 'prerelease' => '', 'prerelease_stability' => ''],
            ],
            Plugins::extractHighestVersions($plugins)
        );
    }

    public static function paginatedResponsesProvider(): iterable
    {
        $page = '[{"key":"myplugin","versions":[{"num":"1.0.0","stability":"stable"}]}]';
        $expected = ['myplugin' => ['stable' => '1.0.0', 'prerelease' => '', 'prerelease_stability' => '']];

        yield 'complete collection' => [[$page, '[]'], $expected, null];
        yield 'unexpected body after the first page' => [[$page, '0', '0', '0'], null, null];
        yield 'invalid JSON after the first page' => [[$page, '{', '{', '{'], null, 'Plugins API error: Syntax error'];
        yield 'HTTP error after the first page' => [[$page, ['body' => '', 'http_code' => 500], ['body' => '', 'http_code' => 500], ['body' => '', 'http_code' => 500]], null, 'Plugins API error: HTTP 500'];
    }

    /**
     * @param array<int, string|array{body: string, http_code: int}> $responses
     */
    #[DataProvider('paginatedResponsesProvider')]
    public function testGetHighestVersionsForGlpiVersion(array $responses, ?array $expected, ?string $logged_error): void
    {
        global $GLPI_CACHE;

        // Fake a valid GLPI Network registration
        $lang = preg_replace('/^([a-z]+)_.+$/', '$1', Session::getLanguage());
        $GLPI_CACHE->set(sprintf('registration_%s_%s_informations', sha1(GLPINetwork::getRegistrationKey()), $lang), ['is_valid' => true]);

        $mock_responses = array_map(
            static fn(string|array $response): MockResponse => is_array($response)
                ? new MockResponse($response['body'], ['http_code' => $response['http_code']])
                : new MockResponse($response),
            $responses
        );
        $http_client = new HttpClient(context: GLPINetwork::class);
        $this->setPrivateProperty($http_client, 'client', new MockHttpClient($mock_responses, 'https://services.glpi-network.com/api/marketplace/'));
        $api = new Plugins();
        $this->setPrivateProperty($api, 'httpClient', $http_client);

        $glpi_version = '99.0.0';
        $this->assertSame($expected, $api->getHighestVersionsForGlpiVersion($glpi_version));
        $this->assertSame(
            $expected !== null,
            $GLPI_CACHE->has('marketplace_versions_for_glpi_' . $glpi_version . '_' . GLPINetwork::getRegistrationKey())
        );
        if ($logged_error !== null) {
            // One error per retry of the failing page
            for ($i = 0; $i < 3; $i++) {
                $this->hasPhpLogRecordThatContains($logged_error, 'error');
            }
        }
    }
}
