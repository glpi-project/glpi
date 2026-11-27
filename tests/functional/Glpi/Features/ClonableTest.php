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

namespace tests\units\Glpi\Features;

use Glpi\Exception\Crud\CloneException;
use Glpi\Features\CloneMapper;
use Glpi\Tests\DbTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Test for the {@link \Glpi\Features\Clonable} feature
 */
class ClonableTest extends DbTestCase
{
    public static function massiveActionTargetingProvider()
    {
        return [
            [\Computer::class, true],
            [\Monitor::class, true],
            [\Software::class, true],
            [\Ticket::class, true],
            [\Plugin::class, false],
            [\Config::class, false],
        ];
    }

    #[DataProvider('massiveActionTargetingProvider')]
    public function testMassiveActionTargeting($class, $result)
    {
        $this->login();
        $ma_prefix = 'MassiveAction' . \MassiveAction::CLASS_ACTION_SEPARATOR;
        $actions = \MassiveAction::getAllMassiveActions($class);
        $this->assertSame($result, array_key_exists($ma_prefix . 'clone', $actions));
        // Create template option never should exist when not targetting a single item
        $this->assertFalse(array_key_exists($ma_prefix . 'create_template', $actions));

        if ($result === true) {
            $item = $this->createItem($class, [
                'name' => 'Test',
                'entities_id' => $this->getTestRootEntity(true),
                'content' => '',
            ], ['content']);
            if ($item->maybeTemplate()) {
                $specific_actions = \MassiveAction::getAllMassiveActions($class, false, $item, $item->getID());
                $this->assertTrue(array_key_exists($ma_prefix . 'create_template', $specific_actions));
            }
        }
    }

    public function testCloneOnReplicaThrows(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $this->login();

        $computer = $this->createItem(\Computer::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $DB->replica = true;
        try {
            $this->expectException(CloneException::class);
            $this->expectExceptionMessage(
                \sprintf('Cannot clone the Computer #%d: the database is a read-only replica.', $computer->getID())
            );
            $computer->clone();
        } finally {
            $DB->replica = false;
        }
    }

    public function testMapperIsCleanedAfterClone(): void
    {
        $this->login();

        $computer = $this->createItem(\Computer::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $clone_id = $computer->clone();
        $this->assertGreaterThan(0, $clone_id);

        // The mapper must not leak entries to the next clone operation
        $this->expectException(InvalidArgumentException::class);
        CloneMapper::getInstance()->getItemId(\Computer::class, $computer->getID());
    }

    public function testMapperIsCleanedWhenCloneIsRefused(): void
    {
        $this->login();

        $computer = $this->createItem(\Computer::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        // Refuse any computer sharing an already used name: the clone creation will be refused
        $this->createItem(\FieldUnicity::class, [
            'name' => 'name uniqueness',
            'itemtype' => \Computer::class,
            '_fields' => ['name'],
            'is_active' => 1,
            'action_refuse' => 1,
            'entities_id' => $this->getTestRootEntity(true),
        ], ['_fields']);

        $this->assertFalse($computer->clone(['name' => __FUNCTION__]));
        $this->hasSessionMessages(ERROR, [
            'Impossible record for Name = ' . __FUNCTION__ . '<br>Other item exist<br>[<a href="/front/computer.form.php?id=' . $computer->getID() . '" data-bs-toggle="tooltip" data-bs-placement="bottom" title="' . __FUNCTION__ . '">' . __FUNCTION__ . '</a> - ID: ' . $computer->getID() . ' - Serial number:  - Entity: Root entity &gt; _test_root_entity]',
        ]);

        // Even on failure, the mapper must be cleaned
        $this->expectException(InvalidArgumentException::class);
        CloneMapper::getInstance()->getItemId(\Computer::class, $computer->getID());
    }

    /**
     * `add()` with a forced id on a clonable itemtype must not be understood as a clone request
     * when the given id does not exist.
     */
    public function testAddWithForcedIdIsNotAClone(): void
    {
        $this->login();

        // Same case as the tickets with a forced id in the test dataset
        $ticket = new \Ticket();
        $forced_id = 99999;
        $this->assertFalse($ticket->getFromDB($forced_id));

        $this->assertSame(
            $forced_id,
            $ticket->add([
                'id' => $forced_id,
                'name' => __FUNCTION__,
                'content' => __FUNCTION__,
                'entities_id' => $this->getTestRootEntity(true),
            ])
        );
        $this->assertTrue($ticket->getFromDB($forced_id));
        $this->assertSame(__FUNCTION__, $ticket->fields['name']);
    }
}
