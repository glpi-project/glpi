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

namespace tests\units\Glpi\Knowbase\Collaboration;

use Glpi\Tests\GLPITestCase;
use Glpi\Tests\Knowbase\Collaboration\CounterActor;
use Glpi\Tests\Knowbase\Collaboration\NoisyActor;
use Glpi\Tests\Knowbase\Collaboration\RaceRunner;
use KnowbaseItem;
use KnowbaseItem_Revision;
use Log;
use stdClass;
use User;

/**
 * Smoke test of the race harness: several processes, each with its own database connection,
 * work on the same committed article.
 */
final class RaceRunnerTest extends GLPITestCase
{
    private const ACTORS = 4;
    private const ITERATIONS = 25;

    private int $article_id;

    public function setUp(): void
    {
        parent::setUp();

        $this->article_id = (int) (new KnowbaseItem())->add([
            'name'     => 'Race harness',
            'answer'   => '<p>Race harness</p>',
            'users_id' => getItemByTypeName(User::class, TU_USER, true),
        ]);
        $this->assertGreaterThan(0, $this->article_id);
    }

    public function tearDown(): void
    {
        global $DB;

        $DB->delete(KnowbaseItem_Revision::getTable(), ['knowbaseitems_id' => $this->article_id]);
        $DB->delete(Log::getTable(), ['itemtype' => KnowbaseItem::class, 'items_id' => $this->article_id]);
        $DB->delete(KnowbaseItem::getTable(), ['id' => $this->article_id]);

        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function race(bool $lock): array
    {
        $arguments = ['article_id' => $this->article_id, 'iterations' => self::ITERATIONS, 'lock' => $lock];

        return (new RaceRunner())->run(array_fill(0, self::ACTORS, [CounterActor::class, $arguments]));
    }

    private function views(): int
    {
        $article = new KnowbaseItem();
        $this->assertTrue($article->getFromDB($this->article_id));

        return (int) $article->fields['view'];
    }

    public function testALockTakenFirstKeepsEveryWrite(): void
    {
        $reports = $this->race(true);

        $this->assertCount(self::ACTORS, array_unique(array_column($reports, 'process_id')));
        $this->assertNotContains(getmypid(), array_column($reports, 'process_id'));
        $this->assertSame(0, array_sum(array_column($reports, 'conflicts')));
        $this->assertSame(self::ACTORS * self::ITERATIONS, $this->views());
    }

    public function testWithoutLockTheActorsReallyOverlap(): void
    {
        $this->race(false);

        // Lost or refused writes prove that the actors ran at the same time: a harness that ran
        // them one after the other would let every test of a lock pass for the wrong reason.
        $this->assertLessThan(self::ACTORS * self::ITERATIONS, $this->views());
        $this->assertGreaterThan(0, $this->views());
    }

    public function testAnActorWritingManyErrorsDoesNotBlockTheRace(): void
    {
        $reports = (new RaceRunner())->run(array_fill(0, 2, [NoisyActor::class, ['bytes' => 200_000]]));

        $this->assertSame([200_704, 200_704], array_column($reports, 'written'));
    }

    public function testAFailingActorIsReported(): void
    {
        $this->expectExceptionMessageMatches('/stdClass failed \(exit code 1\): .*stdClass is not a race actor/s');

        (new RaceRunner())->run([[stdClass::class, []]]);
    }
}
