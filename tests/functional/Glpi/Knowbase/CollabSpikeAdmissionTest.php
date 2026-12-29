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

namespace tests\units\Glpi\Knowbase;

use Glpi\Tests\CollabSpike\Admission;
use Glpi\Tests\CollabSpike\Relay;
use Glpi\Tests\GLPITestCase;

/**
 * P0.4 spike: admission under the per-room cap, one request at a time and with real races.
 */
final class CollabSpikeAdmissionTest extends GLPITestCase
{
    private const JOINER = GLPI_ROOT . '/tests/src/CollabSpike/bin/joiner.php';
    private const ARTICLE = 990001;

    private Admission $admission;

    public function setUp(): void
    {
        parent::setUp();
        Relay::createSchema();
        Admission::createSchema();
        $this->admission = new Admission();
    }

    public function tearDown(): void
    {
        Admission::dropSchema();
        Relay::dropSchema();
        parent::tearDown();
    }

    private function fill(float $now): void
    {
        foreach ([11, 12, 13, 14, 15] as $user) {
            $this->assertTrue($this->admission->admit(self::ARTICLE, $user, 'a', $now)['ok']);
        }
    }

    private function slots(): int
    {
        global $DB;
        return (int) $DB->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . Admission::SLOTS);
    }

    public function testTheSixthUserIsRefusedAndLeavesNothing(): void
    {
        $this->fill(1000);
        $answer = $this->admission->admit(self::ARTICLE, 16, 'a', 1001);
        $this->assertSame(['ok' => false, 'code' => 'ROOM_FULL'], $answer);
        $this->assertSame(5, $this->slots());
        $this->assertSame([11, 12, 13, 14, 15], $this->admission->editors(self::ARTICLE, 1001));
    }

    public function testSeveralTabsOfOneUserCountOnce(): void
    {
        $this->fill(1000);
        $this->assertTrue($this->admission->admit(self::ARTICLE, 11, 'b', 1001)['ok']);
        $this->assertTrue($this->admission->admit(self::ARTICLE, 11, 'c', 1001)['ok']);
        $this->assertCount(5, $this->admission->editors(self::ARTICLE, 1001));
        // Closing one tab of that user does not free the user's place.
        $this->admission->leave(self::ARTICLE, 11, 'a');
        $this->assertFalse($this->admission->admit(self::ARTICLE, 16, 'a', 1002)['ok']);
    }

    public function testRenewalDoesNotTakeASecondPlace(): void
    {
        $this->fill(1000);
        for ($now = 1010; $now < 1200; $now += 20) {
            foreach ([11, 12, 13, 14, 15] as $user) {
                $this->assertTrue($this->admission->admit(self::ARTICLE, $user, 'a', $now)['ok']);
            }
        }
        $this->assertSame(5, $this->slots());
    }

    public function testLeaveFreesThePlaceAtOnce(): void
    {
        $this->fill(1000);
        $this->admission->leave(self::ARTICLE, 13, 'a');
        $this->assertTrue($this->admission->admit(self::ARTICLE, 16, 'a', 1000.1)['ok']);
    }

    public function testAHiddenTabGetsAPullOnlyRenewalAndFreesItsPlace(): void
    {
        $this->fill(1000);
        $this->assertSame(['ok' => true, 'scope' => 'pull'], $this->admission->renewWithoutSlot(self::ARTICLE, 13, 'a'));
        $this->assertTrue($this->admission->admit(self::ARTICLE, 16, 'a', 1001)['ok']);
        // Back to the tab: admission is asked again and may be refused (D16).
        $this->assertFalse($this->admission->admit(self::ARTICLE, 13, 'a', 1002)['ok']);
        // More people than the cap can follow the draft, none of the extra ones holds a place (D38).
        $this->assertSame(5, $this->slots());
    }

    public function testAPlaceIsFreedAfterThirtySecondsWithoutPushOrPull(): void
    {
        $this->fill(1000);
        foreach ([11, 12, 14, 15] as $user) {
            $this->admission->touch(self::ARTICLE, $user, 'a', 1025, true);
        }
        $this->assertFalse($this->admission->admit(self::ARTICLE, 16, 'a', 1029)['ok']);
        $this->assertTrue($this->admission->admit(self::ARTICLE, 16, 'a', 1031)['ok']);
        // The tab that lost its connection asks again and is refused.
        $this->assertFalse($this->admission->admit(self::ARTICLE, 13, 'a', 1032)['ok']);
        $this->assertSame(5, $this->slots());
    }

    public function testAVisibleTabIdleForThirtyMinutesLosesItsPlace(): void
    {
        $this->fill(1000);
        // Everybody keeps polling; user 13 does not touch the editor.
        for ($now = 1020; $now <= 1000 + Admission::IDLE + 20; $now += 20) {
            foreach ([11, 12, 13, 14, 15] as $user) {
                $this->admission->touch(self::ARTICLE, $user, 'a', $now, $user !== 13);
            }
        }
        $this->assertSame([11, 12, 14, 15], $this->admission->editors(self::ARTICLE, $now));
        $this->assertTrue($this->admission->admit(self::ARTICLE, 16, 'a', $now)['ok']);
    }

    public function testRoomsAreIndependent(): void
    {
        $this->fill(1000);
        $this->assertTrue($this->admission->admit(self::ARTICLE + 1, 16, 'a', 1001)['ok']);
    }

    public function testSimultaneousJoinsNeverExceedTheCap(): void
    {
        for ($round = 0; $round < 5; $round++) {
            Admission::createSchema();
            $start = microtime(true) + 1.2;
            $processes = [];
            // Nine users at the same instant, one of them with three tabs.
            $actors = [[21, 'a'], [22, 'a'], [23, 'a'], [24, 'a'], [25, 'a'], [26, 'a'], [27, 'a'], [28, 'a'], [29, 'a'], [21, 'b'], [21, 'c']];
            foreach ($actors as [$user, $tab]) {
                $pipes = [];
                $processes[] = [
                    proc_open([PHP_BINARY, self::JOINER, self::ARTICLE, $user, $tab, $start, 5], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes),
                    $pipes,
                ];
            }
            $admitted = [];
            foreach ($processes as [$process, $pipes]) {
                $output = stream_get_contents($pipes[1]);
                proc_close($process);
                $report = json_decode(trim((string) strrchr("\n" . trim($output), "\n")), true);
                $this->assertIsArray($report, $output);
                $this->assertNull($report['error']);
                if ($report['ok']) {
                    $admitted[$report['user']] = true;
                }
            }
            $this->assertCount(5, $admitted, 'Exactly five distinct users are admitted');
            $editors = $this->admission->editors(self::ARTICLE, microtime(true));
            $this->assertCount(5, $editors);
            $this->assertEqualsCanonicalizing(array_keys($admitted), $editors, 'Refused joins left no slot');
        }
    }
}
