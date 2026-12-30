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

namespace tests\units\Glpi\Api\HL;

use Glpi\Api\HL\OpenAPIGenerator;
use Glpi\Api\HL\Router;
use Glpi\Api\HL\Schemas;
use Glpi\Tests\HLAPITestCase;

class OpenAPIGeneratorTest extends HLAPITestCase
{
    public function testExpandedEndpoints()
    {
        $this->login();
        // Some expanded paths to spot-check
        $to_check = [
            '/Assistance/Ticket',
            '/Assistance/Change',
            '/Assistance/Problem',
            '/Assistance/Ticket/{id}',
            '/Assets/Computer',
            '/Assets/Computer/{id}',
            '/Assets/Monitor/{id}',
        ];
        $generator = new OpenAPIGenerator(Router::getInstance(), Router::API_VERSION);
        $openapi = $generator->getSchema();

        foreach ($to_check as $path) {
            $this->assertArrayHasKey($path, $openapi['paths']);
        }

        // Check that the pre-expanded paths are not present
        $to_check = [
            '/Assistance/{itemtype}',
            '/Assistance/{itemtype}/{id}',
            '/Assets/{itemtype}',
        ];
        foreach ($to_check as $path) {
            $this->assertArrayNotHasKey($path, $openapi['paths']);
        }
    }

    /**
     * Endpoints that get expanded (for example /Assistance/{itemtype} where 'itemtype' is known to be Ticket, Change or Problem)
     * should not list the 'itemtype' parameter in the documentation.
     */
    public function testExpandedAttributesNoParameter()
    {
        $this->login();
        // Some expanded paths to spot-check
        $to_check = [
            ['path' => '/Assistance/Ticket', 'placeholder' => 'itemtype'],
            ['path' => '/Assistance/Change', 'placeholder' => 'itemtype'],
            ['path' => '/Assistance/Problem', 'placeholder' => 'itemtype'],
            ['path' => '/Assistance/Ticket/{id}', 'placeholder' => 'itemtype'],
            ['path' => '/Assistance/Change/{id}', 'placeholder' => 'itemtype'],
            ['path' => '/Assistance/Problem/{id}', 'placeholder' => 'itemtype'],
        ];

        $generator = new OpenAPIGenerator(Router::getInstance(), Router::API_VERSION);
        $openapi = $generator->getSchema();

        foreach ($to_check as $endpoint) {
            $this->assertEmpty(array_filter($openapi['paths'][$endpoint['path']]['get']['parameters'], static fn($v) => isset($v['name']) && $v['name'] === $endpoint['placeholder']));
        }
    }

    private function diffSchemaPaths($snapshot, $schema)
    {
        // Compare OpenAPI route paths and return differences
        $differences = [];
        // ignore "/Assets/Custom' paths
        $snapshot_paths = array_filter($snapshot ?? [], static fn($p) => !str_starts_with($p, '/Assets/Custom'), ARRAY_FILTER_USE_KEY);
        $schema_paths = array_filter($schema ?? [], static fn($p) => !str_starts_with($p, '/Assets/Custom'), ARRAY_FILTER_USE_KEY);
        $common_paths = array_intersect(array_keys($snapshot_paths), array_keys($schema_paths));

        if (count($common_paths) < count($snapshot_paths) || count($common_paths) < count($schema_paths)) {
            $missing_in_schema = array_diff(array_keys($snapshot_paths), array_keys($schema_paths));
            $missing_in_snapshot = array_diff(array_keys($schema_paths), array_keys($snapshot_paths));
            if (!empty($missing_in_schema)) {
                $differences[] = 'Paths missing in schema: ' . implode(', ', $missing_in_schema);
            }
            if (!empty($missing_in_snapshot)) {
                $differences[] = 'Paths missing in snapshot: ' . implode(', ', $missing_in_snapshot);
            }
        }

        foreach ($common_paths as $path) {
            foreach (['get', 'post', 'put', 'delete', 'patch', 'query'] as $method) {
                $snapshot_method = $snapshot_paths[$path][$method] ?? null;
                $schema_method = $schema_paths[$path][$method] ?? null;
                if ($snapshot_method === null && $schema_method === null) {
                    continue;
                } elseif ($snapshot_method === null) {
                    $differences[] = "Method '$method' for path '$path' is missing in the snapshot";
                    continue;
                } elseif ($schema_method === null) {
                    $differences[] = "Method '$method' for path '$path' is missing in the schema";
                    continue;
                }
                if ($snapshot_method !== $schema_method) {
                    $differences[] = "Method '$method' for path '$path' differs between snapshot and schema:\n"
                        . implode("\n", $this->getArrayDiffRecursive($snapshot_method, $schema_method, "paths.$path.$method"));
                }
            }
        }
        return $differences;
    }

    /**
     * @param array $array1
     * @param array $array2
     * @param string $path
     * @return string[] Array of differences (example: Key 'foo.bar.baz' missing in second array, value for key 'foo.bar.qux' differs)
     */
    private function getArrayDiffRecursive($array1, $array2, $path = '')
    {
        $differences = [];
        foreach ($array1 as $key => $value) {
            $current_path = $path === '' ? $key : $path . '.' . $key;
            if (!array_key_exists($key, $array2)) {
                $differences[] = "Key '$current_path' missing in second array";
            } elseif (is_array($value) && is_array($array2[$key])) {
                $nested_diffs = $this->getArrayDiffRecursive($value, $array2[$key], $current_path);
                $differences = array_merge($differences, $nested_diffs);
            } elseif ($value !== $array2[$key]) {
                $differences[] = "Value for key '$current_path' differs";
            }
        }
        foreach ($array2 as $key => $value) {
            $current_path = $path === '' ? $key : $path . '.' . $key;
            if (!array_key_exists($key, $array1)) {
                $differences[] = "Key '$current_path' missing in first array";
            }
        }
        return $differences;
    }

    private function diffSchemaProperties($snapshot_props, $schema_props, $parent_path = '')
    {
        $differences = [];
        $common_props = array_intersect(array_keys($snapshot_props), array_keys($schema_props));

        if ($parent_path === 'Session.active_profile.rights.') {
            return [];
        }

        if (count($common_props) < count($snapshot_props) || count($common_props) < count($schema_props)) {
            $missing_in_schema = array_diff(array_keys($snapshot_props), array_keys($schema_props));
            $missing_in_snapshot = array_diff(array_keys($schema_props), array_keys($snapshot_props));
            if (!empty($missing_in_schema)) {
                $differences[] = 'Properties missing in schema at ' . $parent_path . ': ' . implode(', ', $missing_in_schema);
            }
            if (!empty($missing_in_snapshot)) {
                $differences[] = 'Properties missing in snapshot at ' . $parent_path . ': ' . implode(', ', $missing_in_snapshot);
            }
        }

        foreach ($common_props as $prop_name) {
            $snapshot_prop = $snapshot_props[$prop_name];
            $schema_prop = $schema_props[$prop_name];

            if (in_array($parent_path . $prop_name, ['Dashboard.context', 'DashboardCard.widget', 'UserPreferences.timezone'], true)) {
                // May differ between production and test env. ignore.
                continue;
            }

            // If an enum is present in the property, it should be sorted for stable comparison
            if (isset($snapshot_prop['enum'])) {
                sort($snapshot_prop['enum']);
            }
            if (isset($schema_prop['enum'])) {
                sort($schema_prop['enum']);
            }
            if (isset($snapshot_prop['items']['enum'])) {
                sort($snapshot_prop['items']['enum']);
            }
            if (isset($schema_prop['items']['enum'])) {
                sort($schema_prop['items']['enum']);
            }

            // Recursively compare nested properties
            if (isset($snapshot_prop['properties'], $schema_prop['properties'])) {
                $nested_diffs = $this->diffSchemaProperties(
                    $snapshot_prop['properties'],
                    $schema_prop['properties'],
                    $parent_path . $prop_name . '.'
                );
                $differences = array_merge($differences, $nested_diffs);
            } elseif (isset($snapshot_prop['items']['properties'], $schema_prop['items']['properties'])) {
                $nested_diffs = $this->diffSchemaProperties(
                    $snapshot_prop['items']['properties'],
                    $schema_prop['items']['properties'],
                    $parent_path . $prop_name . '[]' . '.'
                );
                $differences = array_merge($differences, $nested_diffs);
            } elseif ($snapshot_prop != $schema_prop) {
                $differences[] = "Property '$parent_path$prop_name' differs between snapshot and schema\n" . implode("\n\t", $this->getArrayDiffRecursive($snapshot_prop, $schema_prop));
            }
        }

        return $differences;
    }

    private function diffComponentSchemas($snapshot, $schema)
    {
        // Compare OpenAPI component schemas and return differences
        $differences = [];
        // Ignore custom assets
        $snapshot_schemas = array_filter($snapshot['schemas'] ?? [], static fn($k) => !str_starts_with($k, 'Custom'), ARRAY_FILTER_USE_KEY);
        $schema_schemas = array_filter($schema['schemas'] ?? [], static fn($k) => !str_starts_with($k, 'Custom'), ARRAY_FILTER_USE_KEY);
        $common_schemas = array_intersect(array_keys($snapshot_schemas), array_keys($schema_schemas));

        if (count($common_schemas) < count($snapshot_schemas) || count($common_schemas) < count($schema_schemas)) {
            $missing_in_schema = array_diff(array_keys($snapshot_schemas), array_keys($schema_schemas));
            $missing_in_snapshot = array_diff(array_keys($schema_schemas), array_keys($snapshot_schemas));
            if (!empty($missing_in_schema)) {
                $differences[] = 'Component schemas missing in schema: ' . implode(', ', $missing_in_schema);
            }
            if (!empty($missing_in_snapshot)) {
                $differences[] = 'Component schemas missing in snapshot: ' . implode(', ', $missing_in_snapshot);
            }
        }

        foreach ($common_schemas as $schema_name) {
            $snapshot_schema = $snapshot_schemas[$schema_name];
            $schema_schema = $schema_schemas[$schema_name];
            unset($snapshot_schema['description'], $schema_schema['description']);

            // Compare properties recursively
            if (isset($snapshot_schema['properties'], $schema_schema['properties'])) {
                $prop_diffs = $this->diffSchemaProperties(
                    $snapshot_schema['properties'],
                    $schema_schema['properties'],
                    $schema_name . '.'
                );
                $differences = array_merge($differences, $prop_diffs);
            }
            unset($snapshot_schema['properties'], $schema_schema['properties']);
            sort($snapshot_schema);
            sort($schema_schema);
            if ($snapshot_schema !== $schema_schema) {
                $differences[] = "Component schema '$schema_name' differs between snapshot and schema";
            }
        }
        return $differences;
    }

    /**
     * Ensure schemas do not change unexpectedly for API versions
     * @return void
     */
    public function testSchemaSnapshot()
    {
        $this->login();

        $router = Router::getInstance();
        $api_versions = $router::getAPIVersions();
        // Only care about the initial minor versions (2.0.0 and 2.1.0 but not 2.1.1, etc)
        $initial_minor_versions = [];
        foreach ($api_versions as $version_info) {
            if ((int) $version_info['api_version'] === 1) {
                continue;
            }
            $version = $version_info['version'];
            if (preg_match('/\d+\.\d+\.0$/', $version)) {
                $initial_minor_versions[] = $version;
            }
        }

        foreach ($initial_minor_versions as $version) {
            $snapshot_dir = __DIR__ . '/../../../../fixtures/hlapi/snapshots/' . $version;
            $this->assertDirectoryExists($snapshot_dir);
            $openapi_generator = new OpenAPIGenerator($router, $version);

            $path_snapshot_file = $snapshot_dir . '/paths.json';
            $this->assertFileExists($path_snapshot_file, "Snapshot paths file does not exist for version $version: $path_snapshot_file");
            $path_snapshot = json_decode(file_get_contents($path_snapshot_file), true);
            $path_differences = $this->diffSchemaPaths($path_snapshot, $openapi_generator->generatePathSnapshot());
            unset($path_snapshot);

            $component_snapshot_file = $snapshot_dir . '/components.json';
            $this->assertFileExists($component_snapshot_file, "Snapshot components file does not exist for version $version: $component_snapshot_file");
            $component_snapshot = json_decode(file_get_contents($component_snapshot_file), true);
            $component_differences = $this->diffComponentSchemas($component_snapshot, ['schemas' => $openapi_generator->generateComponentsSnapshot()]);
            unset($component_snapshot);
            gc_collect_cycles();

            if (!empty($path_differences) || !empty($component_differences)) {
                $this->fail("Schema for v{$version} does not match snapshot:\n" . implode("\n", $path_differences + $component_differences));
            }
        }
    }

    public function testCommonOpenAPITypos(): void
    {
        $typos = [];

        $fn_check_props = static function ($properties, $parent_path) use (&$fn_check_props, &$typos) {
            foreach ($properties as $prop_name => $prop) {
                if (isset($prop['min'])) {
                    $typos[$parent_path . '.' . $prop_name]['min'] = 'minimum';
                }
                if (isset($prop['max'])) {
                    $typos[$parent_path . '.' . $prop_name]['max'] = 'maximum';
                }
                if (isset($prop['step'])) {
                    $typos[$parent_path . '.' . $prop_name]['step'] = 'multipleOf';
                }

                if ($prop['type'] === 'object' && isset($prop['properties'])) {
                    $fn_check_props($prop['properties'], $parent_path . '.' . $prop_name);
                } elseif ($prop['type'] === 'array' && isset($prop['items']['properties'])) {
                    $fn_check_props($prop['items']['properties'], $parent_path . '.' . $prop_name . '[]');
                }

                // ensure enums are simple lists, not associative arrays
                if (isset($prop['enum']) && !array_is_list($prop['enum'])) {
                    $typos[$parent_path . '.' . $prop_name]['enum'] = 'enum should be a simple list, not an associative array';
                }
                if (isset($prop['items']['enum']) && !array_is_list($prop['items']['enum'])) {
                    $typos[$parent_path . '.' . $prop_name]['items.enum'] = 'items.enum should be a simple list, not an associative array';
                }
            }
        };

        $schemas = Schemas::getInstance()->getAllSchemas(true);
        foreach ($schemas as $schema_name => $schema) {
            $fn_check_props($schema['properties'] ?? $schema['items']['properties'] ?? [], $schema_name);
        }

        if (!empty($typos)) {
            self::fail("Found possible typos in OpenAPI schema: \n\t" . implode("\n\t", array_map(
                static fn($path, $typo) => "$path: " . implode(', ', array_map(
                    static fn($wrong, $correct) => "'$wrong' should be '$correct'",
                    array_keys($typo),
                    array_values($typo)
                )),
                array_keys($typos),
                $typos
            )));
        }
    }

    public function testPropertyNamedComputationIsKept(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'computation' => ['type' => 'string', 'computation' => 'SQL expression'],
            ],
        ];

        $this->assertSame(
            ['type' => 'object', 'properties' => ['computation' => ['type' => 'string']]],
            $this->callPrivateMethod(new OpenAPIGenerator(Router::getInstance(), Router::API_VERSION), 'cleanVendorExtensions', $schema)
        );
    }
}
