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

namespace tests\unit\Glpi\Knowbase\Collaboration;

use Glpi\DBAL\QueryParam;
use Glpi\Exception\Database\StatementException;
use Glpi\Tests\DbTestCase;
use KnowbaseItem;

/**
 * What the collaboration tables must guarantee by themselves, on every supported database engine.
 */
final class StorageSchemaTest extends DbTestCase
{
    private const ROOMS = 'glpi_knowbases_collaborations_rooms';
    private const UPDATES = 'glpi_knowbases_collaborations_updates';

    private function createRoom(string $language = ''): int
    {
        global $DB;

        $this->login();
        $article = $this->createItem(KnowbaseItem::class, ['name' => 'Room', 'answer' => '<p>Room</p>']);
        $DB->insert(self::ROOMS, ['knowbaseitems_id' => $article->getID(), 'language' => $language]);

        return $DB->insertId();
    }

    /** The payload never goes into the text of the query: it would end in the logs on an error. */
    private function appendUpdate(int $room_id, int $sequence, string $payload): void
    {
        global $DB;

        $statement = $DB->prepare($DB->buildInsert(self::UPDATES, [
            'knowbases_collaborations_rooms_id' => new QueryParam(),
            'generation'                        => new QueryParam(),
            'sequence'                          => new QueryParam(),
            'protocol_version'                  => new QueryParam(),
            'kind'                              => new QueryParam(),
            'payload'                           => new QueryParam(),
            'payload_bytes'                     => new QueryParam(),
            'tab'                               => new QueryParam(),
        ]));
        $DB->executeStatement(
            $statement,
            [$room_id, 1, $sequence, 1, $sequence === 0 ? 'seed' : 'update', $payload, strlen($payload), 'tab'],
            ['i', 'i', 'i', 'i', 's', 's', 'i', 's']
        );
    }

    public function testAnEmptyRoomHasTheDocumentedStartingValues(): void
    {
        global $DB;

        $room = $DB->request(['FROM' => self::ROOMS, 'WHERE' => ['id' => $this->createRoom()]])->current();

        $this->assertSame(1, $room['generation']);
        $this->assertSame(-1, $room['last_sequence']);
        $this->assertSame(0, $room['last_save_sequence']);
        $this->assertSame('active', $room['state']);
        $this->assertSame('', $room['language']);
    }

    public function testABinaryPayloadIsStoredByteForByte(): void
    {
        global $DB;

        // Every byte value, the characters that need escaping, then enough to exceed a plain BLOB.
        $payload = implode('', array_map(chr(...), range(0, 255))) . "'\\\"\0\x1a\n\r" . random_bytes(100_000);
        $room_id = $this->createRoom();

        $this->appendUpdate($room_id, 0, $payload);

        $stored = $DB->request([
            'FROM'  => self::UPDATES,
            'WHERE' => ['knowbases_collaborations_rooms_id' => $room_id],
        ])->current();
        $this->assertSame($payload, $stored['payload']);
        $this->assertSame(strlen($payload), $stored['payload_bytes']);
    }

    public function testASequenceIsUsedOnlyOnceInAGeneration(): void
    {
        $room_id = $this->createRoom();
        $this->appendUpdate($room_id, 0, 'first seed');

        $this->expectException(StatementException::class);
        $this->expectExceptionMessage('Duplicate entry');
        $this->appendUpdate($room_id, 0, 'second seed');
    }

    public function testAnArticleHasOnlyOneRoomForItsOriginalLanguage(): void
    {
        global $DB;

        $room_id = $this->createRoom();
        $article_id = $DB->request(['FROM' => self::ROOMS, 'WHERE' => ['id' => $room_id]])->current()['knowbaseitems_id'];

        // The original language is an empty string, never NULL: a unique key does not protect NULL.
        $statement = $DB->prepare($DB->buildInsert(self::ROOMS, [
            'knowbaseitems_id' => new QueryParam(),
            'language'         => new QueryParam(),
        ]));
        $DB->executeStatement($statement, [$article_id, 'fr_FR'], ['i', 's']);
        $this->assertSame(2, countElementsInTable(self::ROOMS, ['knowbaseitems_id' => $article_id]));

        $this->expectException(StatementException::class);
        $this->expectExceptionMessage('Duplicate entry');
        $DB->executeStatement($statement, [$article_id, ''], ['i', 's']);
    }
}
