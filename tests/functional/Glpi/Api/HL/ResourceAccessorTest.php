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

use CommonITILObject;
use Computer;
use Document_Item;
use Glpi\Api\HL\Controller\AbstractController;
use Glpi\Api\HL\Controller\AdministrationController;
use Glpi\Api\HL\Controller\AssetController;
use Glpi\Api\HL\Controller\DropdownController;
use Glpi\Api\HL\Doc\Schema;
use Glpi\Api\HL\FileUpload\FileManager;
use Glpi\Api\HL\ResourceAccessor;
use Glpi\Api\HL\Router;
use Glpi\Api\HL\Search\CursorPagination;
use Glpi\DBAL\QueryExpression;
use Glpi\Tests\DbTestCase;
use InvalidArgumentException;
use Manufacturer;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Ticket;

class ResourceAccessorTest extends DbTestCase
{
    public static function getInputParamsBySchemaProvider()
    {
        $schema_a = [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'comment' => ['type' => 'string'],
                'renamed' => ['type' => 'string', 'x-field' => 'old_name'],
                'status' => [
                    'type' => 'object',
                    'x-join' => [],
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'name' => ['type' => 'string'],
                    ],
                ],
            ],
        ];
        return [
            [$schema_a, ['name' => 'Test', 'status' => 4, 'renamed' => 'test', 'extra' => 'not exist'], ['name' => 'Test', 'status' => 4, 'old_name' => 'test']],
            [$schema_a, ['name' => 'Test', 'status' => ['id' => 4]], ['name' => 'Test', 'status' => 4]],
        ];
    }

    #[DataProvider('getInputParamsBySchemaProvider')]
    public function testGetInputParamsBySchema($schema, $request_params, $expected)
    {
        $this->assertEquals($expected, ResourceAccessor::getInputParamsBySchema($schema, $request_params));
    }

    public function testCreateWithInvalidProperties()
    {
        $schema_with_validation = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 32, 'required' => true],
                'age' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 120, 'required' => true],
                'height' => ['type' => 'number', 'minimum' => 10, 'required' => true],
                'weight' => ['type' => 'number', 'maximum' => 300, 'multipleOf' => 0.5, 'required' => true],
                'eye_color' => ['type' => 'number', 'required' => true],
            ],
        ];

        $invalid_data = [
            'name' => str_repeat('a', 40), // Exceeds maxLength
            'age' => -5, // Below minimum
            'height' => 5, // Below minimum
            'weight' => 349.8, // Above maximum and not multiple of 0.5
            // Missing required eye_color
        ];

        $response = ResourceAccessor::createBySchema($schema_with_validation, $invalid_data, ['', '']);
        $this->assertEquals(400, $response->getStatusCode());
        $response_data = json_decode((string) $response->getBody(), true);
        $this->assertEquals(AbstractController::ERROR_INVALID_PARAMETER, $response_data['status']);
        $this->assertEquals('Invalid input parameters', $response_data['title']);
        $this->assertArrayHasKey('detail', $response_data);
        $this->assertCount(5, $response_data['detail']);
        $this->assertArrayIsEqualIgnoringKeysOrder([
            [
                'error' => 'maxLength',
                'message' => 'This field must be at most 32 characters long',
                'maxLength' => 32,
            ],
        ], $response_data['detail']['name']);
        $this->assertArrayIsEqualIgnoringKeysOrder([
            [
                'error' => 'range',
                'message' => 'This field must be between 0 and 120',
                'minimum' => 0,
                'maximum' => 120,
            ],
        ], $response_data['detail']['age']);
        $this->assertArrayIsEqualIgnoringKeysOrder([
            [
                'error' => 'minimum',
                'message' => 'This field must be at least 10',
                'minimum' => 10,
            ],
        ], $response_data['detail']['height']);
        $this->assertArrayIsEqualIgnoringKeysOrder([
            [
                'error' => 'maximum',
                'message' => 'This field must be at most 300',
                'maximum' => 300,
            ],
            [
                'error' => 'multipleOf',
                'message' => 'This field must be a multiple of 0.5',
                'multipleOf' => 0.5,
            ],
        ], $response_data['detail']['weight']);
        $this->assertArrayIsEqualIgnoringKeysOrder([
            [
                'error' => 'required',
                'message' => 'This field is required',
            ],
        ], $response_data['detail']['eye_color']);
    }

    public function testUpdateWithInvalidProperties()
    {
        $schema_with_validation = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 32, 'required' => true],
                'age' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 120, 'required' => true],
                'height' => ['type' => 'number', 'minimum' => 10, 'required' => true],
                'weight' => ['type' => 'number', 'maximum' => 300, 'required' => true],
                'eye_color' => ['type' => 'number', 'required' => true],
            ],
        ];

        $invalid_data = [
            'name' => str_repeat('a', 40), // Exceeds maxLength
            'age' => -5, // Below minimum
            'height' => 5, // Below minimum
            'weight' => 350, // Above maximum
            // Missing required eye_color
        ];

        // unlike create, update will ignore missing required fields as they are expected to be already set in the existing resource
        $response = ResourceAccessor::updateBySchema($schema_with_validation, ['id' => 1], $invalid_data);
        $this->assertEquals(400, $response->getStatusCode());
        $response_data = json_decode((string) $response->getBody(), true);
        $this->assertEquals(AbstractController::ERROR_INVALID_PARAMETER, $response_data['status']);
        $this->assertEquals('Invalid input parameters', $response_data['title']);
        $this->assertArrayHasKey('detail', $response_data);
        $this->assertCount(4, $response_data['detail']);
        $this->assertArrayIsEqualIgnoringKeysOrder([
            [
                'error' => 'maxLength',
                'message' => 'This field must be at most 32 characters long',
                'maxLength' => 32,
            ],
        ], $response_data['detail']['name']);
        $this->assertArrayIsEqualIgnoringKeysOrder([
            [
                'error' => 'range',
                'message' => 'This field must be between 0 and 120',
                'minimum' => 0,
                'maximum' => 120,
            ],
        ], $response_data['detail']['age']);
        $this->assertArrayIsEqualIgnoringKeysOrder([
            [
                'error' => 'minimum',
                'message' => 'This field must be at least 10',
                'minimum' => 10,
            ],
        ], $response_data['detail']['height']);
        $this->assertArrayIsEqualIgnoringKeysOrder([
            [
                'error' => 'maximum',
                'message' => 'This field must be at most 300',
                'maximum' => 300,
            ],
        ], $response_data['detail']['weight']);
    }

    public function testValidatePreconditions(): void
    {
        $ticket = new Ticket();
        $ticket->fields = [
            'id' => 1,
            'name' => 'Test Ticket',
            'content' => 'This is a test ticket.',
            'date_mod' => '2026-09-01 12:00:00',
        ];
        $rm = new ReflectionMethod(ResourceAccessor::class, 'validatePreconditions');

        $this->assertEmpty($rm->invoke(null, $ticket, [
            'If-Modified-Since' => ['2026-08-15 12:00:00'],
        ]));
        $this->assertArrayHasKey('If-Modified-Since', $rm->invoke(null, $ticket, [
            'If-Modified-Since' => ['2026-09-02 2:00:00'],
        ]));

        $this->assertEmpty($rm->invoke(null, $ticket, [
            'If-Unmodified-Since' => ['2026-09-02 12:00:00'],
        ]));
        $this->assertArrayHasKey('If-Unmodified-Since', $rm->invoke(null, $ticket, [
            'If-Unmodified-Since' => ['2026-08-15 12:00:00'],
        ]));
    }

    public function testValidatePreconditionsRejectsMalformedHeader(): void
    {
        $ticket = new Ticket();
        $ticket->fields = [
            'id' => 1,
            'date_mod' => '2026-09-01 12:00:00',
        ];
        $rm = new ReflectionMethod(ResourceAccessor::class, 'validatePreconditions');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value for If-Modified-Since header.');
        $rm->invoke(null, $ticket, [
            'If-Modified-Since' => ['not-a-date'],
        ]);
    }

    public function testValidatePreconditionsRejectsConflictingHeaders(): void
    {
        $ticket = new Ticket();
        $ticket->fields = [
            'id' => 1,
            'date_mod' => '2026-09-01 12:00:00',
        ];
        $rm = new ReflectionMethod(ResourceAccessor::class, 'validatePreconditions');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('If-Modified-Since and If-Unmodified-Since headers cannot be used together.');
        $rm->invoke(null, $ticket, [
            'If-Modified-Since' => ['2026-09-01 12:00:00'],
            'If-Unmodified-Since' => ['2026-09-01 12:00:00'],
        ]);
    }

    public function testSinglePictureRemovalKeepsFileOnRollback(): void
    {
        global $DB;

        $monitor_model = $this->createItem(\MonitorModel::class, [
            'name' => __FUNCTION__,
        ]);
        $monitor_model_id = $monitor_model->getID();

        $picture_path = \Toolbox::savePicture(GLPI_ROOT . '/tests/fixtures/uploads/bar.png', '', true);
        $this->assertIsString($picture_path);

        $DB->update(\MonitorModel::getTable(), [
            'picture_front' => $picture_path,
        ], [
            'id' => $monitor_model_id,
        ]);

        $monitor_model = new \MonitorModel();
        $this->assertTrue($monitor_model->getFromDB($monitor_model_id));

        $schema = [
            'type' => 'object',
            'properties' => [
                'picture_front_upload' => [
                    'type' => 'string',
                    'x-input-field' => 'picture_front',
                    'x-file-upload-options' => [
                        'upload_as' => FileManager::UPLOAD_AS_PICTURE,
                    ],
                ],
            ],
        ];
        $request_params = [
            'picture_front_upload' => '',
        ];
        $rollback_journal = [
            'documents' => [],
            'files' => [],
            'pictures' => [],
            'deferred_picture_deletions' => [],
        ];

        $full_picture_path = GLPI_PICTURE_DIR . '/' . $picture_path;
        $this->assertFileExists($full_picture_path);

        $rm = new ReflectionMethod(ResourceAccessor::class, 'handlePostCreateOrUpdate');

        $DB->beginTransaction();
        try {
            $rm->invokeArgs(null, [$monitor_model, $schema, $request_params, ['id' => $monitor_model_id], &$rollback_journal]);
            throw new RuntimeException('Simulated later post-action failure');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated later post-action failure', $e->getMessage());
        } finally {
            $DB->rollBack();
        }

        $reloaded_monitor_model = new \MonitorModel();
        $this->assertTrue($reloaded_monitor_model->getFromDB($monitor_model_id));
        $this->assertSame($picture_path, $reloaded_monitor_model->fields['picture_front']);
        $this->assertFileExists($full_picture_path);
        $this->assertSame([$picture_path], $rollback_journal['deferred_picture_deletions']);

        FileManager::deletePicture($picture_path);
    }

    public function testLinkCreatedDocumentsToItemThrowsWhenAssociationIsRejected(): void
    {
        global $DB;

        $this->login();

        $source_ticket = $this->createItem(Ticket::class, [
            'name' => __FUNCTION__ . '_source',
            'content' => __FUNCTION__ . '_source',
        ]);
        $target_ticket = $this->createItem(Ticket::class, [
            'name' => __FUNCTION__ . '_target',
            'content' => __FUNCTION__ . '_target',
        ]);
        $document = $this->addDocumentToItem('association-rejection.txt', __FUNCTION__, $source_ticket);

        $rm = new ReflectionMethod(ResourceAccessor::class, 'linkCreatedDocumentsToItem');
        $original_slave = $DB->slave;
        $DB->slave = true;
        try {
            $rm->invoke(null, [$document], $target_ticket->getID(), Ticket::class);
            $this->fail('Expected the document association to be rejected.');
        } catch (RuntimeException $e) {
            $this->assertSame('Failed to link uploaded document to item', $e->getMessage());
        } finally {
            $DB->slave = $original_slave;
        }

        $this->assertEquals(0, countElementsInTable(Document_Item::getTable(), [
            'documents_id' => $document->getID(),
            'items_id' => $target_ticket->getID(),
            'itemtype' => Ticket::class,
            'timeline_position' => CommonITILObject::NO_TIMELINE,
        ]));
    }

    public function testSearchCursors(): void
    {
        global $DB;

        $this->login();

        $test_entity_id = $this->getTestRootEntity(true);
        for ($i = 0; $i < 30; $i++) {
            $DB->insert('glpi_computers', [
                'name' => __FUNCTION__ . str_pad($i, 3, '0', STR_PAD_LEFT),
                'entities_id' => $test_entity_id,
            ]);
        }

        $prefix = __FUNCTION__;
        $schema = AssetController::getKnownSchemas(Router::API_VERSION)['Computer'];
        $fn_search = static function (array $params) use ($schema, $prefix) {
            $response = ResourceAccessor::searchBySchema($schema, $params + [
                'filter' => 'name=like=' . $prefix . '*',
                'limit' => 10,
            ]);
            return [
                array_column(json_decode((string) $response->getBody(), true), 'name'),
                $response->getHeaders(),
                $response->getStatusCode(),
            ];
        };
        $fn_names = static fn(int $from, int $to) => array_map(
            static fn($i) => $prefix . str_pad($i, 3, '0', STR_PAD_LEFT),
            range($from, $to)
        );

        // First page (offset-based)
        [$names, $headers, $status] = $fn_search([]);
        $this->assertEquals($fn_names(0, 9), $names);
        $this->assertEquals(206, $status);
        $this->assertEquals('0-9/30', $headers['Content-Range'][0]);
        $this->assertArrayNotHasKey('GLPI-Previous-Cursor', $headers);
        $this->assertArrayHasKey('GLPI-Next-Cursor', $headers);

        // Second page
        [$names, $headers, $status] = $fn_search(['cursor' => $headers['GLPI-Next-Cursor'][0]]);
        $this->assertEquals($fn_names(10, 19), $names);
        $this->assertEquals(206, $status);
        $this->assertArrayNotHasKey('Content-Range', $headers);
        $this->assertArrayHasKey('GLPI-Previous-Cursor', $headers);
        $this->assertArrayHasKey('GLPI-Next-Cursor', $headers);

        // Third (last) page
        [$names, $headers, $status] = $fn_search(['cursor' => $headers['GLPI-Next-Cursor'][0]]);
        $this->assertEquals($fn_names(20, 29), $names);
        $this->assertEquals(200, $status);
        $this->assertArrayHasKey('GLPI-Previous-Cursor', $headers);
        $this->assertArrayNotHasKey('GLPI-Next-Cursor', $headers);

        // Back to the second page
        [$names, $headers] = $fn_search(['cursor' => $headers['GLPI-Previous-Cursor'][0]]);
        $this->assertEquals($fn_names(10, 19), $names);
        $this->assertArrayHasKey('GLPI-Previous-Cursor', $headers);
        $this->assertArrayHasKey('GLPI-Next-Cursor', $headers);

        // Back to the first page
        [$names, $headers] = $fn_search(['cursor' => $headers['GLPI-Previous-Cursor'][0]]);
        $this->assertEquals($fn_names(0, 9), $names);
        $this->assertArrayNotHasKey('GLPI-Previous-Cursor', $headers);
        $this->assertArrayHasKey('GLPI-Next-Cursor', $headers);

        // Descending sort
        [$names, $headers] = $fn_search(['sort' => 'name:desc']);
        $this->assertEquals(array_reverse($fn_names(20, 29)), $names);
        [$names, $headers] = $fn_search(['sort' => 'name:desc', 'cursor' => $headers['GLPI-Next-Cursor'][0]]);
        $this->assertEquals(array_reverse($fn_names(10, 19)), $names);
        [$names] = $fn_search(['sort' => 'name:desc', 'cursor' => $headers['GLPI-Previous-Cursor'][0]]);
        $this->assertEquals(array_reverse($fn_names(20, 29)), $names);

        // Cursor used with a different sort than it was generated for
        $response = ResourceAccessor::searchBySchema($schema, [
            'filter' => 'name=like=' . __FUNCTION__ . '*',
            'limit' => 10,
            'cursor' => $headers['GLPI-Next-Cursor'][0],
        ]);
        $this->assertEquals(400, $response->getStatusCode());

        // Invalid cursor
        $response = ResourceAccessor::searchBySchema($schema, [
            'filter' => 'name=like=' . __FUNCTION__ . '*',
            'cursor' => 'not a cursor',
        ]);
        $this->assertEquals(400, $response->getStatusCode());
    }

    public function testSearchCursorsAdjacentPages(): void
    {
        global $DB;

        $this->login();

        $test_entity_id = $this->getTestRootEntity(true);
        for ($i = 0; $i < 30; $i++) {
            $DB->insert('glpi_computers', [
                'name' => __FUNCTION__ . str_pad($i, 3, '0', STR_PAD_LEFT),
                'entities_id' => $test_entity_id,
            ]);
        }

        $prefix = __FUNCTION__;
        $schema = AssetController::getKnownSchemas(Router::API_VERSION)['Computer'];
        $fn_search = static function (array $params) use ($schema, $prefix) {
            $response = ResourceAccessor::searchBySchema($schema, $params + [
                'filter' => 'name=like=' . $prefix . '*',
                'limit' => 5,
                'cursor_adjacent_pages' => 2,
            ]);
            $headers = $response->getHeaders();
            return [
                array_column(json_decode((string) $response->getBody(), true), 'name'),
                isset($headers['GLPI-Adjacent-Cursors']) ? json_decode($headers['GLPI-Adjacent-Cursors'][0], true) : null,
            ];
        };
        // Names of the items on the given 1-based page
        $fn_page = static fn(int $page) => array_map(
            static fn($i) => $prefix . str_pad($i, 3, '0', STR_PAD_LEFT),
            range(($page - 1) * 5, $page * 5 - 1)
        );

        // First page has no previous pages, and the cursors for the next two pages
        [$names, $adjacent] = $fn_search([]);
        $this->assertEquals($fn_page(1), $names);
        $this->assertEquals(['1', '2'], array_map('strval', array_keys($adjacent)));

        // Jump to page 3 and then check all pages around it
        [$names, $adjacent] = $fn_search(['cursor' => $adjacent['2']]);
        $this->assertEquals($fn_page(3), $names);
        $this->assertEquals(['-2', '-1', '1', '2'], array_map('strval', array_keys($adjacent)));
        foreach ([-2 => 1, -1 => 2, 1 => 4, 2 => 5] as $offset => $page) {
            [$names] = $fn_search(['cursor' => $adjacent[(string) $offset]]);
            $this->assertEquals($fn_page($page), $names, "Page offset {$offset}");
        }

        // Only the cursors for pages that exist are given
        [$names, $adjacent] = $fn_search(['cursor' => $adjacent['2']]);
        $this->assertEquals($fn_page(5), $names);
        $this->assertEquals(['-2', '-1', '1'], array_map('strval', array_keys($adjacent)));

        // Disabled by default
        $response = ResourceAccessor::searchBySchema($schema, ['filter' => 'name=like=' . $prefix . '*', 'limit' => 5]);
        $this->assertArrayNotHasKey('GLPI-Adjacent-Cursors', $response->getHeaders());

        // The number of adjacent pages is capped
        [, $adjacent] = $fn_search(['cursor_adjacent_pages' => 10, 'limit' => 2]);
        $this->assertEquals(['1', '2', '3'], array_map('strval', array_keys($adjacent)));
    }

    public function testSearchCursorsComputedSort(): void
    {
        $this->login();

        $schema = AssetController::getKnownSchemas(Router::API_VERSION)['Computer'];
        $schema['properties']['computed_name'] = [
            'type' => Schema::TYPE_STRING,
            'computation' => new QueryExpression('UPPER(`_`.`name`)'),
        ];

        // Computed values are SELECT aliases and cannot be used in the WHERE clause of a cursor condition
        $response = ResourceAccessor::searchBySchema($schema, [
            'sort' => 'computed_name',
            'limit' => 10,
            'cursor' => 'any-cursor',
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertStringContainsString('computed', $body['detail'] ?? $body['title'] ?? '');
    }

    public static function searchCursorsComplexProvider(): iterable
    {
        yield 'mixed directions' => ['sort' => 'contact:asc,name:desc', 'limit' => 5];
        yield 'nullable with duplicates' => ['sort' => 'serial', 'limit' => 5];
        yield 'nullable desc with secondary sort' => ['sort' => 'serial:desc,contact', 'limit' => 4];
        yield 'nullable on both sorts in mixed directions' => ['sort' => 'contact:desc,serial:asc', 'limit' => 4];
        yield 'joined nullable property' => ['sort' => 'manufacturer.name', 'limit' => 5];
        yield 'joined property with multiple mixed sorts' => ['sort' => 'manufacturer.name:desc,serial:asc,name:desc', 'limit' => 3];
        yield 'explicit id desc' => ['sort' => 'id:desc', 'limit' => 5];
        yield 'single item pages' => ['sort' => 'serial:desc,contact:desc', 'limit' => 1];
        yield 'single page' => ['sort' => 'contact', 'limit' => 100];
        yield 'page size matching total' => ['sort' => 'serial', 'limit' => 23];
        yield 'filter on joined property' => ['sort' => 'serial:desc', 'limit' => 3, 'manufacturer_filter' => 'A'];
        yield 'filter and sort on joined property' => ['sort' => 'manufacturer.name:desc,contact', 'limit' => 4, 'manufacturer_filter' => 'B'];
    }

    /**
     * Walk through all pages forwards and then backwards using cursors and compare to the expected order computed independently of the database.
     */
    #[DataProvider('searchCursorsComplexProvider')]
    public function testSearchCursorsComplex(string $sort, int $limit, ?string $manufacturer_filter = null): void
    {
        global $DB;

        $this->login();

        $prefix = __FUNCTION__;
        $test_entity_id = $this->getTestRootEntity(true);
        $manufacturers = [
            0 => null,
            1 => $this->createItem(Manufacturer::class, ['name' => $prefix . 'A']),
            2 => $this->createItem(Manufacturer::class, ['name' => $prefix . 'B']),
        ];

        // 23 rows so that pages are uneven, with NULLs and duplicate values in the sorted fields
        $rows = [];
        for ($i = 0; $i < 23; $i++) {
            $manufacturer = $manufacturers[$i % 3];
            $row = [
                'name' => $prefix . str_pad($i, 3, '0', STR_PAD_LEFT),
                'serial' => $i % 4 === 0 ? null : 'S' . ($i % 3),
                'contact' => $i % 5 === 0 ? null : 'C' . ($i % 2),
                'manufacturers_id' => $manufacturer?->getID() ?? 0,
                'entities_id' => $test_entity_id,
            ];
            $DB->insert('glpi_computers', $row);
            $row['id'] = $DB->insertId();
            $row['manufacturer.name'] = $manufacturer?->fields['name'];
            $rows[] = $row;
        }

        // Compute the expected order
        $sort_order = [];
        foreach (explode(',', $sort) as $s) {
            $parts = explode(':', $s);
            $sort_order[$parts[0]] = strtoupper($parts[1] ?? 'ASC');
        }
        $sort_order['id'] ??= 'ASC';
        if ($manufacturer_filter !== null) {
            $rows = array_filter($rows, static fn($row) => $row['manufacturer.name'] === $prefix . $manufacturer_filter);
        }
        usort($rows, static function ($a, $b) use ($sort_order) {
            foreach ($sort_order as $field => $direction) {
                if ($a[$field] === $b[$field]) {
                    continue;
                }
                // MySQL considers NULL lower than any other value
                if ($a[$field] === null) {
                    $cmp = -1;
                } elseif ($b[$field] === null) {
                    $cmp = 1;
                } else {
                    $cmp = $a[$field] <=> $b[$field];
                }
                return $direction === 'DESC' ? -$cmp : $cmp;
            }
            return 0;
        });
        $expected_pages = array_chunk(array_column($rows, 'name'), $limit);

        $filter = 'name=like=' . $prefix . '*';
        if ($manufacturer_filter !== null) {
            $filter .= ';manufacturer.name=="' . $prefix . $manufacturer_filter . '"';
        }
        $schema = AssetController::getKnownSchemas(Router::API_VERSION)['Computer'];
        $fn_search = static function (?string $cursor) use ($schema, $filter, $sort, $limit) {
            $params = [
                'filter' => $filter,
                'sort' => $sort,
                'limit' => $limit,
            ];
            if ($cursor !== null) {
                $params['cursor'] = $cursor;
            }
            $response = ResourceAccessor::searchBySchema($schema, $params);
            return [
                array_column(json_decode((string) $response->getBody(), true), 'name'),
                $response->getHeaders(),
                $response->getStatusCode(),
            ];
        };

        // Forwards
        $pages = [];
        $cursor = null;
        do {
            [$names, $headers, $status] = $fn_search($cursor);
            $pages[] = $names;
            $cursor = $headers['GLPI-Next-Cursor'][0] ?? null;
            $this->assertEquals($cursor !== null ? 206 : 200, $status);
            if (count($pages) === 1) {
                $this->assertArrayNotHasKey('GLPI-Previous-Cursor', $headers);
            } else {
                $this->assertArrayHasKey('GLPI-Previous-Cursor', $headers);
            }
        } while ($cursor !== null && count($pages) <= count($expected_pages));
        $this->assertEquals($expected_pages, $pages);

        // Backwards from the last page
        $pages = [array_pop($pages)];
        $cursor = $headers['GLPI-Previous-Cursor'][0] ?? null;
        while ($cursor !== null && count($pages) <= count($expected_pages)) {
            [$names, $headers] = $fn_search($cursor);
            array_unshift($pages, $names);
            $this->assertArrayHasKey('GLPI-Next-Cursor', $headers);
            $cursor = $headers['GLPI-Previous-Cursor'][0] ?? null;
        }
        $this->assertEquals($expected_pages, $pages);
    }

    /**
     * Cursors should be resilient to data changes between requests, unlike offsets.
     */
    public function testSearchCursorsWithDataChanges(): void
    {
        global $DB;

        $this->login();

        $prefix = __FUNCTION__;
        $test_entity_id = $this->getTestRootEntity(true);
        $ids = [];
        for ($i = 0; $i < 10; $i++) {
            $DB->insert('glpi_computers', [
                'name' => $prefix . str_pad($i, 3, '0', STR_PAD_LEFT),
                'entities_id' => $test_entity_id,
            ]);
            $ids[$i] = $DB->insertId();
        }

        $schema = AssetController::getKnownSchemas(Router::API_VERSION)['Computer'];
        $fn_search = static function (array $params) use ($schema, $prefix) {
            $response = ResourceAccessor::searchBySchema($schema, $params + [
                'filter' => 'name=like=' . $prefix . '*',
                'sort' => 'name',
                'limit' => 4,
            ]);
            return [
                array_map(
                    static fn($name) => substr($name, strlen($prefix)),
                    array_column(json_decode((string) $response->getBody(), true), 'name')
                ),
                $response->getHeaders(),
            ];
        };

        [$names, $headers] = $fn_search([]);
        $this->assertEquals(['000', '001', '002', '003'], $names);

        // Delete the last record of the page (the one the cursor points to) and the first record of the next page, then add a record which sorts between them
        $DB->delete('glpi_computers', ['id' => [$ids[3], $ids[4]]]);
        $DB->insert('glpi_computers', [
            'name' => $prefix . '0035',
            'entities_id' => $test_entity_id,
        ]);

        [$names, $headers] = $fn_search(['cursor' => $headers['GLPI-Next-Cursor'][0]]);
        $this->assertEquals(['0035', '005', '006', '007'], $names);

        // Only 3 records remain before the new one
        [$names, $headers] = $fn_search(['cursor' => $headers['GLPI-Previous-Cursor'][0]]);
        $this->assertEquals(['000', '001', '002'], $names);
        $this->assertArrayNotHasKey('GLPI-Previous-Cursor', $headers);
        $this->assertArrayHasKey('GLPI-Next-Cursor', $headers);
    }

    /**
     * Cursor values are client-controlled so they must be escaped
     */
    public function testSearchCursorsTamperedValue(): void
    {
        global $DB;

        $this->login();

        $test_entity_id = $this->getTestRootEntity(true);
        for ($i = 0; $i < 3; $i++) {
            $DB->insert('glpi_computers', [
                'name' => __FUNCTION__ . $i,
                'entities_id' => $test_entity_id,
            ]);
        }

        $cursor = CursorPagination::generateCursorToken(
            CursorPagination::TYPE_NEXT,
            ['name' => "zzz' OR '1'='1", 'id' => 0],
            ['name' => 'ASC', 'id' => 'ASC']
        );
        $response = ResourceAccessor::searchBySchema(AssetController::getKnownSchemas(Router::API_VERSION)['Computer'], [
            'filter' => 'name=like=' . __FUNCTION__ . '*',
            'sort' => 'name',
            'cursor' => $cursor,
        ]);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertSame([], json_decode((string) $response->getBody(), true));
    }

    /**
     * Properties from one-to-many joins have no single value per record to base a cursor position on
     */
    public function testSearchCursorsArrayJoinedSort(): void
    {
        global $DB;

        $this->login();

        $test_entity_id = $this->getTestRootEntity(true);
        for ($i = 0; $i < 3; $i++) {
            $DB->insert('glpi_computers', [
                'name' => __FUNCTION__ . $i,
                'entities_id' => $test_entity_id,
            ]);
        }
        $schema = AssetController::getKnownSchemas(Router::API_VERSION)['Computer'];

        foreach (['group.name', 'name,group.id:desc'] as $sort) {
            // Offset-based pagination still works, but no cursors are given
            $response = ResourceAccessor::searchBySchema($schema, [
                'filter' => 'name=like=' . __FUNCTION__ . '*',
                'sort' => $sort,
                'limit' => 2,
            ]);
            $this->assertEquals(206, $response->getStatusCode());
            $this->assertCount(2, json_decode((string) $response->getBody(), true));
            $headers = $response->getHeaders();
            $this->assertEquals('0-1/3', $headers['Content-Range'][0]);
            $this->assertArrayNotHasKey('GLPI-Previous-Cursor', $headers);
            $this->assertArrayNotHasKey('GLPI-Next-Cursor', $headers);
        }

        // A cursor cannot be used with such a sort
        $cursor = CursorPagination::generateCursorToken(
            CursorPagination::TYPE_NEXT,
            ['group.name' => 'Group', 'id' => 0],
            ['group.name' => 'ASC', 'id' => 'ASC']
        );
        $response = ResourceAccessor::searchBySchema($schema, [
            'filter' => 'name=like=' . __FUNCTION__ . '*',
            'sort' => 'group.name',
            'cursor' => $cursor,
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertStringContainsString('group.name', json_decode((string) $response->getBody(), true)['title']);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $params
     * @return list<int> IDs in the order they are returned when following the next cursors
     */
    private function getIDsFollowingNextCursors(array $schema, array $params, int $max_pages): array
    {
        $ids = [];
        $cursor = null;
        $pages = 0;
        do {
            $response = ResourceAccessor::searchBySchema($schema, $cursor === null ? $params : $params + ['cursor' => $cursor]);
            array_push($ids, ...array_column(json_decode((string) $response->getBody(), true), 'id'));
            $cursor = $response->getHeaders()['GLPI-Next-Cursor'][0] ?? null;
            $pages++;
        } while ($cursor !== null && $pages < $max_pages);
        return $ids;
    }

    public static function sortDirectionProvider(): iterable
    {
        yield 'ascending' => ['direction' => 'asc'];
        yield 'descending' => ['direction' => 'desc'];
    }

    #[DataProvider('sortDirectionProvider')]
    public function testSearchCursorsWithEncodedStoredValues(string $direction): void
    {
        global $DB;

        $this->login();

        $test_entity_id = $this->getTestRootEntity(true);
        $expected_ids = [];
        for ($i = 0; $i < 4; $i++) {
            $DB->insert('glpi_computers', [
                'name' => __FUNCTION__ . ' A&#38;B',
                'entities_id' => $test_entity_id,
            ]);
            $expected_ids[] = $DB->insertId();
        }

        $schema = AssetController::getKnownSchemas(Router::API_VERSION)['Computer'];
        $params = ['filter' => 'name=like=' . __FUNCTION__ . '*', 'sort' => "name:{$direction}", 'limit' => 1];
        $DB->setMustUnsanitizeData(true);
        try {
            $ids = $this->getIDsFollowingNextCursors($schema, $params, 6);
            $response = ResourceAccessor::searchBySchema($schema, $params + ['cursor_adjacent_pages' => 3]);
            $adjacent = json_decode($response->getHeaders()['GLPI-Adjacent-Cursors'][0], true);
            $third_page = ResourceAccessor::searchBySchema($schema, $params + ['cursor' => $adjacent['2']]);
        } finally {
            $DB->setMustUnsanitizeData(false);
        }

        $this->assertSame($expected_ids, $ids);
        $this->assertSame([$expected_ids[2]], array_column(json_decode((string) $third_page->getBody(), true), 'id'));
    }

    public function testSearchCursorsWithLiteralNullString(): void
    {
        global $DB;

        $this->login();

        $test_entity_id = $this->getTestRootEntity(true);
        $expected_ids = [];
        foreach (['null', 'null', 'zzz'] as $serial) {
            $DB->insert('glpi_computers', [
                'name' => __FUNCTION__,
                'serial' => new QueryExpression("'{$serial}'"),
                'entities_id' => $test_entity_id,
            ]);
            $expected_ids[] = $DB->insertId();
        }

        $ids = $this->getIDsFollowingNextCursors(
            AssetController::getKnownSchemas(Router::API_VERSION)['Computer'],
            ['filter' => 'name==' . __FUNCTION__, 'sort' => 'serial', 'limit' => 1],
            5
        );
        $this->assertSame($expected_ids, $ids);
    }

    #[DataProvider('sortDirectionProvider')]
    public function testSearchCursorsWithFloatSort(string $direction): void
    {
        global $DB;

        $this->login();

        $ids_by_depth = [];
        foreach ([0.25, 0.33, 0.33, 0.33, 0.5] as $depth) {
            $DB->insert('glpi_computermodels', ['name' => __FUNCTION__, 'depth' => $depth]);
            $ids_by_depth[(string) $depth][] = $DB->insertId();
        }
        $expected_ids = array_merge(...array_values($direction === 'asc' ? $ids_by_depth : array_reverse($ids_by_depth, true)));

        $ids = $this->getIDsFollowingNextCursors(
            DropdownController::getKnownSchemas(Router::API_VERSION)['ComputerModel'],
            ['filter' => 'name==' . __FUNCTION__, 'sort' => "depth:{$direction}", 'limit' => 1],
            7
        );
        $this->assertSame($expected_ids, $ids);
    }

    public function testSearchCursorsLongTextSort(): void
    {
        global $DB;

        $this->login();

        $test_entity_id = $this->getTestRootEntity(true);
        for ($i = 0; $i < 3; $i++) {
            $DB->insert('glpi_computers', [
                'name' => __FUNCTION__ . $i,
                'comment' => "comment {$i}",
                'entities_id' => $test_entity_id,
            ]);
        }
        $schema = AssetController::getKnownSchemas(Router::API_VERSION)['Computer'];
        $params = ['filter' => 'name=like=' . __FUNCTION__ . '*', 'sort' => 'comment', 'limit' => 1];

        $response = ResourceAccessor::searchBySchema($schema, $params + ['start' => 1, 'cursor_adjacent_pages' => 3]);
        $this->assertEquals(206, $response->getStatusCode());
        $this->assertSame([__FUNCTION__ . '1'], array_column(json_decode((string) $response->getBody(), true), 'name'));
        $this->assertArrayNotHasKey('GLPI-Previous-Cursor', $response->getHeaders());
        $this->assertArrayNotHasKey('GLPI-Next-Cursor', $response->getHeaders());
        $this->assertArrayNotHasKey('GLPI-Adjacent-Cursors', $response->getHeaders());

        $cursor = CursorPagination::generateCursorToken(
            CursorPagination::TYPE_NEXT,
            ['comment' => 'a', 'id' => 0],
            ['comment' => 'ASC', 'id' => 'ASC']
        );
        $response = ResourceAccessor::searchBySchema($schema, $params + ['cursor' => $cursor]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertStringContainsString('comment', json_decode((string) $response->getBody(), true)['title']);
    }

    public function testSearchCursorsCompletenameSort(): void
    {
        $this->login();

        $response = ResourceAccessor::searchBySchema(
            AdministrationController::getKnownSchemas(Router::API_VERSION)['Entity'],
            ['sort' => 'completename', 'limit' => 1]
        );
        $this->assertArrayHasKey('GLPI-Next-Cursor', $response->getHeaders());
    }

    public function testCursorTokenKeepsUnicodeUnescaped(): void
    {
        $value = str_repeat('ж', 255);
        $token = CursorPagination::generateCursorToken(CursorPagination::TYPE_NEXT, ['name' => $value], ['name' => 'ASC']);

        $this->assertLessThan(1024, strlen($token));
        $this->assertSame($value, CursorPagination::decodeCursorToken($token)['sort'][0]['value']);
    }

    public function testGetOneIgnoresCursorParameters(): void
    {
        $this->login();

        $computer = $this->createItem(Computer::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $after_computer = CursorPagination::generateCursorToken(
            CursorPagination::TYPE_NEXT,
            ['id' => $computer->getID()],
            ['id' => 'ASC']
        );

        foreach ([$after_computer, 'not a cursor'] as $cursor) {
            $response = ResourceAccessor::getOneBySchema(
                AssetController::getKnownSchemas(Router::API_VERSION)['Computer'],
                ['id' => $computer->getID()],
                ['cursor' => $cursor, 'cursor_adjacent_pages' => 3]
            );
            $this->assertEquals(200, $response->getStatusCode());
        }
    }

    public function testSearchCursorsOmittedWhenTooLong(): void
    {
        global $DB;

        $this->login();

        $test_entity_id = $this->getTestRootEntity(true);
        foreach (['A', 'B' . str_repeat('ж', 400), 'C', 'D'] as $i => $completename) {
            $DB->insert('glpi_locations', [
                'name' => __FUNCTION__ . $i,
                'completename' => $completename,
                'entities_id' => $test_entity_id,
            ]);
        }
        $schema = DropdownController::getKnownSchemas(Router::API_VERSION)['Location'];
        $params = [
            'filter' => 'name=like=' . __FUNCTION__ . '*',
            'sort' => 'completename',
            'limit' => 1,
            'cursor_adjacent_pages' => 3,
        ];

        $first_page = ResourceAccessor::searchBySchema($schema, $params)->getHeaders();
        $this->assertArrayHasKey('GLPI-Next-Cursor', $first_page);
        $adjacent = json_decode($first_page['GLPI-Adjacent-Cursors'][0], true);
        $this->assertSame([1, 3], array_keys($adjacent));

        // The long value is on the second page, which must still be reported as partial
        foreach ([['start' => 1], ['cursor' => $first_page['GLPI-Next-Cursor'][0]]] as $position) {
            $response = ResourceAccessor::searchBySchema($schema, $params + $position);
            $this->assertEquals(206, $response->getStatusCode());
            $this->assertCount(1, json_decode((string) $response->getBody(), true));
            $this->assertArrayNotHasKey('GLPI-Previous-Cursor', $response->getHeaders());
            $this->assertArrayNotHasKey('GLPI-Next-Cursor', $response->getHeaders());
        }

        $last_page = ResourceAccessor::searchBySchema($schema, $params + ['cursor' => $adjacent[3]]);
        $this->assertEquals(200, $last_page->getStatusCode());
        $this->assertSame(['D'], array_column(json_decode((string) $last_page->getBody(), true), 'completename'));
    }
}
