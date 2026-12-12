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

namespace tests\units;

use CronTask;
use CronTaskLog;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Search;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Transport\NullTransport;
use User;

/* Test for inc/crontask.class.php */

class CronTaskTest extends DbTestCase
{
    public function testCronTemp()
    {
        //create some files
        $filenames = [
            'recent_file.txt',
            'file1.txt',
            'file2.txt',
            'file3.txt',
            'file4.txt',
        ];
        foreach ($filenames as $filename) {
            $this->assertNotFalse(file_put_contents(GLPI_TMP_DIR . '/' . $filename, bin2hex(random_bytes(20))));
        }

        //create auto_orient directory
        if (!file_exists(GLPI_TMP_DIR . '/auto_orient/')) {
            $this->assertTrue(mkdir(GLPI_TMP_DIR . '/auto_orient/', 0o755, true));
        }

        $tmp_dir_iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(GLPI_TMP_DIR, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($tmp_dir_iterator as $path) {
            if (basename($path) !== 'recent_file.txt') {
                // change the modification date of the file to make it considered as "not recent"
                $this->assertTrue(touch($path, time() - (HOUR_TIMESTAMP * 2)), 'Cannot set time on file ' . $path);
            }
        }

        // launch Cron for cleaning _tmp directory
        $mode = - CronTask::MODE_EXTERNAL; // force
        CronTask::launch($mode, 5, 'temp');

        $nb_file = $this->getFileCountRecursively(GLPI_TMP_DIR);
        $this->assertEquals(1, $nb_file); // only recent_file.txt should be preserved
    }

    public function testCronSessionRemovesOnlyExpiredRememberMeTokens(): void
    {
        global $DB;

        $user = getItemByTypeName(User::class, TU_USER);
        $token_uids = [
            'expired_rememberme' => bin2hex(random_bytes(8)),
            'active_rememberme' => bin2hex(random_bytes(8)),
            'expired_other_type' => bin2hex(random_bytes(8)),
        ];
        $tokens = [
            [
                'token_uid' => $token_uids['expired_rememberme'],
                'type' => 'rememberme',
                'date_expiration' => date('Y-m-d H:i:s', time() - MINUTE_TIMESTAMP),
            ],
            [
                'token_uid' => $token_uids['active_rememberme'],
                'type' => 'rememberme',
                'date_expiration' => date('Y-m-d H:i:s', time() + HOUR_TIMESTAMP),
            ],
            [
                'token_uid' => $token_uids['expired_other_type'],
                'type' => 'api',
                'date_expiration' => date('Y-m-d H:i:s', time() - MINUTE_TIMESTAMP),
            ],
        ];

        foreach ($tokens as $token) {
            $this->assertNotFalse($DB->insert('glpi_usertokens', [
                'users_id' => $user->getID(),
                'type' => $token['type'],
                'token_uid' => $token['token_uid'],
                'token_hash' => 'test-token-hash',
                'date_expiration' => $token['date_expiration'],
            ]));
        }

        CronTask::cronSession(new CronTask());

        $this->assertSame(0, countElementsInTable('glpi_usertokens', [
            'token_uid' => $token_uids['expired_rememberme'],
        ]));
        $this->assertSame(1, countElementsInTable('glpi_usertokens', [
            'token_uid' => $token_uids['active_rememberme'],
        ]));
        $this->assertSame(1, countElementsInTable('glpi_usertokens', [
            'token_uid' => $token_uids['expired_other_type'],
        ]));
    }


    public function getFileCountRecursively($path)
    {

        $dir = new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS);
        $files = new RecursiveIteratorIterator(
            $dir,
            RecursiveIteratorIterator::CHILD_FIRST
        );
        return iterator_count($files);
    }

    public static function registerProvider()
    {
        return [
            [
                'itemtype'        => 'CoreNonExistent',
                'name'            => 'CoreTest1',
                'should_register' => false, // Non-existent core class
            ],
            [
                'itemtype'        => 'CronTask',
                'name'            => 'CoreTest2',
                'should_register' => true, // Existing core class
            ],
            [
                'itemtype'        => 'Glpi\Marketplace\Controller',
                'name'            => 'CoreTest3',
                'should_register' => true, // Existing core namespaced class
            ],
            [
                'itemtype'        => 'PluginTestItemtype',
                'name'            => 'PluginTest1',
                'should_register' => true, // Plugin class. Existence not checked.
            ],
            [
                'itemtype'        => 'GlpiPlugin\\Tester\\TestItemtype',
                'name'            => 'NamespacedPluginTest1',
                'should_register' => true, // Plugin class with namespace. Existence not checked.
            ],
        ];
    }

    #[DataProvider('registerProvider')]
    public function testRegister(string $itemtype, string $name, bool $should_register)
    {
        $result = CronTask::register($itemtype, $name, 30);
        if ($should_register) {
            $this->assertNotFalse($result);
        } else {
            $this->assertFalse($result);
        }
    }

    public static function unregisterProvider()
    {
        // Only plugins are supported with the unregister method.
        return [
            [
                'plugin_name'       => 'Test',
                'itemtype'          => 'PluginTestItemtype',
                'name'              => 'PluginTest1',
                'should_unregister' => true,
            ],
            [
                'plugin_name'       => 'Tester',
                'itemtype'          => 'GlpiPlugin\\Tester\\TestItemtype',
                'name'              => 'NamespacedPluginTest1',
                'should_unregister' => true,
            ],
            [
                'plugin_name'       => 'Tester',
                'itemtype'          => 'GlpiPlugin\\TesterNg\\TestItemtype',
                'name'              => 'NamespacedPluginTest2',
                'should_unregister' => false, // plugin name does not match class namespace
            ],
        ];
    }

    #[DataProvider('unregisterProvider')]
    public function testUnregister(string $plugin_name, string $itemtype, string $name, bool $should_unregister)
    {
        global $DB;

        // Register task .
        $plugin_task = CronTask::register($itemtype, $name, 30, []);
        $this->assertNotFalse($plugin_task);

        // Check the task has been created in DB
        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => CronTask::getTable(),
            'WHERE'  => ['itemtype' => $itemtype, 'name' => $name],
        ]);
        $this->assertEquals(1, $iterator->count());

        // Try un-registering the task
        $result = CronTask::unregister($plugin_name);
        $this->assertTrue($result);

        // Check delete actually worked
        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => CronTask::getTable(),
            'WHERE'  => ['itemtype' => $itemtype, 'name' => $name],
        ]);
        $this->assertEquals($should_unregister ? 0 : 1, $iterator->count());
    }

    public static function getNeedToRunProvider()
    {
        return [
            [
                'itemtype'    => 'CronTask',
                'name'        => 'CoreTest1',
                'should_run'  => true,
            ],
            [
                'itemtype'    => 'Glpi\Marketplace\Controller',
                'name'        => 'CoreTest2',
                'should_run'  => true,
            ],
            [
                'itemtype'    => 'PluginTestItemtype',
                'name'        => 'PluginTest1',
                'should_run'  => false, // Inactive plugin
            ],
            [
                'itemtype'    => 'PluginTesterItemtype',
                'name'        => 'PluginTest2',
                'should_run'  => true,
            ],
            [
                'itemtype'    => 'GlpiPlugin\\Tester\\TestItemtype',
                'name'        => 'NamespacedPluginTest',
                'should_run'  => true,
            ],
        ];
    }

    #[DataProvider('getNeedToRunProvider')]
    public function testGetNeedToRun(string $itemtype, string $name, bool $should_run)
    {
        global $DB;

        // Deactivate all registered tasks
        $crontask = new CronTask();
        $this->assertTrue($DB->update(CronTask::getTable(), ['state' => CronTask::STATE_DISABLE], [new QueryExpression('true')]));
        $this->assertFalse($crontask->getNeedToRun());

        // Register task for active plugin.
        $plugin_task = CronTask::register(
            $itemtype,
            $name,
            30,
            [
                'state'   => CronTask::STATE_WAITING,
                'hourmin' => 0,
                'hourmax' => 24,
            ]
        );
        $this->assertNotFalse($plugin_task);
        $this->assertEquals($should_run, $crontask->getNeedToRun());
        if ($should_run) {
            $this->assertEquals($itemtype, $crontask->fields['itemtype']);
            $this->assertEquals($name, $crontask->fields['name']);
        }
    }

    public function testMethodsPresence()
    {
        global $DB;

        $iterator = $DB->request(['FROM' => CronTask::getTable()]);

        foreach ($iterator as $row) {
            $itemtype = $row['itemtype'];
            $this->assertTrue(
                class_exists($itemtype),
                sprintf(
                    'Class %1$s from crontask table does not exists.',
                    $itemtype
                )
            );

            $method = 'cron' . ucfirst($row['name']);
            $this->assertTrue(
                method_exists($itemtype, $method),
                sprintf(
                    'Method %1$s::%2$s does not exists!',
                    $itemtype,
                    $method
                )
            );
        }
    }

    public function testCronTaskLogDoesNotCreateHistoryOnParent(): void
    {
        global $DB;

        $crontask = $this->createItem(CronTask::class, [
            'itemtype'  => CronTask::class,
            'name'      => 'test_no_history',
            'frequency' => MINUTE_TIMESTAMP,
        ]);

        $log_count_before = countElementsInTable(\Log::getTable(), [
            'itemtype' => CronTask::class,
            'items_id' => $crontask->getID(),
        ]);

        // Simulate what CronTask::start() and CronTask::stop() do: add CronTaskLog entries
        $this->createItem(
            CronTaskLog::class,
            [
                'crontasks_id'    => $crontask->getID(),
                'date'            => date('Y-m-d H:i:s'),
                'content'         => 'Starting',
                'crontasklogs_id' => 0,
                'state'           => CronTaskLog::STATE_START,
                'volume'          => 0,
                'elapsed'         => 0.0,
            ]
        );
        $this->createItem(
            CronTaskLog::class,
            [
                'crontasks_id'    => $crontask->getID(),
                'date'            => date('Y-m-d H:i:s'),
                'content'         => 'Stopping',
                'crontasklogs_id' => 0,
                'state'           => CronTaskLog::STATE_STOP,
                'volume'          => 1,
                'elapsed'         => 0.1,
            ]
        );

        $log_count_after = countElementsInTable(\Log::getTable(), [
            'itemtype' => CronTask::class,
            'items_id' => $crontask->getID(),
        ]);

        $this->assertSame(
            $log_count_before,
            $log_count_after,
            'CronTaskLog entries must not generate history entries on the parent CronTask'
        );
    }

    public function testShowFormWithLastRunAndNullNextRun(): void
    {
        $this->login();

        $crontask = $this->createItem(CronTask::class, [
            'itemtype'  => CronTask::class,
            'name'      => 'test_null_next_run',
            'frequency' => MINUTE_TIMESTAMP,
            'hourmin'   => 0,
            'hourmax'   => 24,
            'lastrun'   => '2025-01-01 10:00:00',
            'next_run'  => null,
        ]);
        $this->assertNull($crontask->fields['next_run']);

        ob_start();
        $this->assertTrue($crontask->showForm($crontask->getID()));
        $html = ob_get_clean();

        $this->assertStringContainsString(__('As soon as possible'), $html);
    }

    public static function manualExecutionStateProvider(): iterable
    {
        yield 'disabled task stays disabled' => [
            'initial_state'  => CronTask::STATE_DISABLE,
            'error_count'    => 0,
            'expected_state' => CronTask::STATE_DISABLE,
        ];
        yield 'task in error goes back to waiting' => [
            'initial_state'  => CronTask::STATE_ERROR,
            'error_count'    => CronTask::MAX_ERROR_COUNT,
            'expected_state' => CronTask::STATE_WAITING,
        ];
        yield 'aborted task goes back to waiting' => [
            'initial_state'  => CronTask::STATE_ABORTED,
            'error_count'    => 0,
            'expected_state' => CronTask::STATE_WAITING,
        ];
    }

    #[DataProvider('manualExecutionStateProvider')]
    public function testManualExecutionState(int $initial_state, int $error_count, int $expected_state): void
    {
        $crontask = new CronTask();
        $this->assertTrue($crontask->getFromDBbyName(CronTask::class, 'graph'));
        $this->updateItem(CronTask::class, $crontask->getID(), [
            'state'       => $initial_state,
            'error_count' => $error_count,
            'allowmode'   => CronTask::MODE_INTERNAL | CronTask::MODE_EXTERNAL,
        ]);

        // Manual execution, as done from the crontask form
        $this->assertSame('graph', CronTask::launch(-CronTask::MODE_INTERNAL, 1, 'graph'));

        $this->assertTrue($crontask->getFromDB($crontask->getID()));
        $this->assertSame($expected_state, $crontask->fields['state']);
        $this->assertSame(0, $crontask->fields['error_count']);
    }

    public function testDuplicateCronTaskName()
    {
        global $DB;

        $names = [];
        $iterator = $DB->request([
            'SELECT' => ['itemtype', 'name'],
            'FROM'   => CronTask::getTable(),
        ]);

        foreach ($iterator as $row) {
            $names[] = $row['name'];
        }

        $duplicates = array_diff_assoc($names, array_unique($names));

        $this->assertEmpty(
            $duplicates,
            sprintf(
                'Some cron tasks share the same name across itemtypes: %s',
                implode(', ', array_unique($duplicates))
            )
        );
    }

    public function testShowHistoryLinksToTheWholeRun(): void
    {
        $this->login();

        $crontask = $this->createItem(CronTask::class, [
            'itemtype'  => CronTask::class,
            'name'      => 'test_history_detail',
            'frequency' => MINUTE_TIMESTAMP,
        ]);

        // A run is stored as a start log, followed by the logs added during the run and the stop log
        $start_log = $this->createItem(CronTaskLog::class, [
            'crontasks_id'    => $crontask->getID(),
            'date'            => date('Y-m-d H:i:s'),
            'content'         => 'Run mode: CLI',
            'crontasklogs_id' => 0,
            'state'           => CronTaskLog::STATE_START,
            'volume'          => 0,
            'elapsed'         => 0,
        ]);
        $this->createItem(CronTaskLog::class, [
            'crontasks_id'    => $crontask->getID(),
            'date'            => date('Y-m-d H:i:s'),
            'content'         => 'Detail logged during the run',
            'crontasklogs_id' => $start_log->getID(),
            'state'           => CronTaskLog::STATE_RUN,
            'volume'          => 0,
            'elapsed'         => 0,
        ]);
        $this->createItem(CronTaskLog::class, [
            'crontasks_id'    => $crontask->getID(),
            'date'            => date('Y-m-d H:i:s'),
            'content'         => 'Action completed, fully processed',
            'crontasklogs_id' => $start_log->getID(),
            'state'           => CronTaskLog::STATE_STOP,
            'volume'          => 1,
            'elapsed'         => 0.1,
        ]);

        // The runs list must link to the start log, which groups all the logs of the run
        ob_start();
        $crontask->showHistory();
        $html = ob_get_clean();
        $this->assertStringContainsString("data-glpi-reload-tab=\"crontasklogs_id={$start_log->getID()}\"", $html);

        // The detail of the run must display the logs added during the run
        $_GET['crontasklogs_id'] = $start_log->getID();
        ob_start();
        $crontask->showHistory();
        $html = ob_get_clean();
        unset($_GET['crontasklogs_id']);
        $this->assertStringContainsString('Detail logged during the run', $html);
    }

    public function testOldRunCannotCompleteItsReplacement(): void
    {
        global $DB;

        $old = $this->createItem(CronTask::class, [
            'itemtype' => CronTask::class,
            'name' => 'test_replaced_run',
            'frequency' => MINUTE_TIMESTAMP,
        ]);
        $this->assertTrue($old->start());
        $DB->update(CronTask::getTable(), [
            'lastrun' => QueryFunction::dateSub(QueryFunction::now(), 2, 'HOUR'),
        ], ['id' => $old->getID()]);
        CronTask::cronWatcher(new CronTask());

        $replacement = new CronTask();
        $this->assertTrue($replacement->getFromDB($old->getID()));
        $this->assertSame(CronTask::STATE_RUNNING, $replacement->fields['state']);
        $this->assertFalse($replacement->start());

        // An administrator can still manually unlock the old run.
        $DB->update(CronTask::getTable(), [
            'state' => CronTask::STATE_WAITING,
        ], ['id' => $old->getID()]);
        $this->assertTrue($replacement->start());
        $this->assertFalse($old->end(1));
        $current = CronTask::getById($old->getID());
        $this->assertSame(CronTask::STATE_RUNNING, $current->fields['state']);
        $this->assertSame(0, $current->fields['error_count']);
        $this->assertTrue($replacement->end(1));
    }

    public function testWatcherUnlocksDeadTasks(): void
    {
        global $DB;

        $tasks = [
            // Running for 2 hours with a 1 minute frequency, considered as dead
            'dead'    => ['frequency' => MINUTE_TIMESTAMP, 'minutes' => 120, 'errors' => 0, 'state' => CronTask::STATE_WAITING, 'expected_errors' => 1],
            // Dead again after previous errors, stopped in error state
            'failing' => ['frequency' => MINUTE_TIMESTAMP, 'minutes' => 120, 'errors' => CronTask::MAX_ERROR_COUNT - 1, 'state' => CronTask::STATE_ERROR, 'expected_errors' => CronTask::MAX_ERROR_COUNT],
            // Running for 30 minutes, may still be running
            'recent'  => ['frequency' => MINUTE_TIMESTAMP, 'minutes' => 30, 'errors' => 0, 'state' => CronTask::STATE_RUNNING, 'expected_errors' => 0],
            // Running for 2 hours with a 1 day frequency, may still be running
            'daily'   => ['frequency' => DAY_TIMESTAMP, 'minutes' => 120, 'errors' => 0, 'state' => CronTask::STATE_RUNNING, 'expected_errors' => 0],
        ];
        $ids = [];
        $paths = [];
        $start_id = null;
        foreach ($tasks as $name => $values) {
            $crontask = $this->createItem(CronTask::class, [
                'itemtype'  => CronTask::class,
                'name'      => 'test_watcher_' . $name,
                'frequency' => $values['frequency'],
            ]);
            $token = bin2hex(random_bytes(16));
            $paths[] = $path = GLPI_LOCK_DIR . '/cron-' . $token . '.lock';
            $this->assertTrue(touch($path));
            if ($name === 'failing') {
                $start_id = $this->createItem(CronTaskLog::class, [
                    'crontasks_id' => $crontask->getID(),
                    'crontasklogs_id' => 0,
                    'date' => date('Y-m-d H:i:s'),
                    'state' => CronTaskLog::STATE_START,
                    'elapsed' => 0,
                    'volume' => 0,
                    'content' => 'Run mode',
                ])->getID();
                file_put_contents($path, $start_id . "\n");
            }
            $DB->update(CronTask::getTable(), [
                'state'       => CronTask::STATE_RUNNING,
                'run_token'   => $token,
                'error_count' => $values['errors'],
                'lastrun'     => QueryFunction::dateSub(QueryFunction::now(), $values['minutes'], 'MINUTE'),
            ], ['id' => $crontask->getID()]);
            $ids[$name] = $crontask->getID();
        }

        CronTask::cronWatcher(new CronTask());

        foreach ($tasks as $name => $values) {
            $crontask = new CronTask();
            $this->assertTrue($crontask->getFromDB($ids[$name]));
            $this->assertSame($values['state'], $crontask->fields['state'], $name);
            $this->assertSame($values['expected_errors'], $crontask->fields['error_count'], $name);
            if ($values['expected_errors'] > $values['errors']) {
                $this->assertGreaterThan(time(), strtotime($crontask->fields['next_run']));
                $failures = (new CronTaskLog())->find([
                    'crontasks_id' => $crontask->getID(),
                    'state' => CronTaskLog::STATE_ERROR,
                ]);
                $this->assertCount(1, $failures);
                $failure = reset($failures);
                $this->assertSame($name === 'failing' ? $start_id : $failure['id'], $failure['crontasklogs_id']);
            }
        }
        foreach ($paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    #[TestWith([0, CronTask::STATE_WAITING])]
    #[TestWith([CronTask::MAX_ERROR_COUNT - 1, CronTask::STATE_ERROR])]
    public function testSchedulerRecoversTheWatcherBeforeSelectingTasks(int $previous_errors, int $expected_state): void
    {
        global $CFG_GLPI, $DB;

        $this->login();
        $config = $CFG_GLPI;
        $watcher = new CronTask();
        $this->assertTrue($watcher->getFromDBByCrit(['itemtype' => CronTask::class, 'name' => 'watcher']));
        $token = bin2hex(random_bytes(16));
        $path = GLPI_LOCK_DIR . '/cron-' . $token . '.lock';
        $this->assertTrue(touch($path));
        try {
            $CFG_GLPI['use_notifications'] = 0;
            $DB->update(CronTask::getTable(), ['state' => CronTask::STATE_DISABLE], ['mode' => CronTask::MODE_INTERNAL]);
            $this->assertFalse(CronTask::mustRunWebTasks());
            $DB->update(CronTask::getTable(), [
                'state' => CronTask::STATE_RUNNING,
                'mode' => CronTask::MODE_INTERNAL,
                'run_token' => $token,
                'error_count' => $previous_errors,
                'frequency' => MINUTE_TIMESTAMP,
                'lastrun' => QueryFunction::now(),
            ], ['id' => $watcher->getID()]);
            $this->assertFalse(CronTask::mustRunWebTasks());

            $DB->update(CronTask::getTable(), [
                'lastrun' => QueryFunction::dateSub(QueryFunction::now(), 2, 'HOUR'),
            ], ['id' => $watcher->getID()]);
            $this->assertTrue(CronTask::mustRunWebTasks());
            CronTask::launch(CronTask::MODE_INTERNAL, 0);
            $this->assertTrue($watcher->getFromDB($watcher->getID()));
            $this->assertSame($expected_state, $watcher->fields['state']);
            $this->assertNull($watcher->fields['run_token']);
            $this->assertFileDoesNotExist($path);
            $this->assertSame($token, $watcher->fields['pending_alert_token']);
            $this->assertTrue(CronTask::mustRunWebTasks());

            CronTask::cronWatcher(new CronTask());
            $this->assertTrue($watcher->getFromDB($watcher->getID()));
            $this->assertSame($token, $watcher->fields['pending_alert_token']);

            $this->assertTrue($watcher->update([
                'id' => $watcher->getID(),
                'run_token' => $token,
                'pending_alert_token' => null,
            ]));
            $this->assertTrue($watcher->getFromDB($watcher->getID()));
            $this->assertNull($watcher->fields['run_token']);
            $this->assertSame($token, $watcher->fields['pending_alert_token']);

            $other = $this->createItem(CronTask::class, [
                'itemtype' => CronTask::class,
                'name' => 'second_stopped_task',
                'frequency' => MINUTE_TIMESTAMP,
            ]);
            $DB->update(CronTask::getTable(), [
                'state' => CronTask::STATE_ERROR,
                'mode' => CronTask::MODE_EXTERNAL,
                'pending_alert_token' => bin2hex(random_bytes(16)),
            ], ['id' => $other->getID()]);

            $CFG_GLPI['use_notifications'] = 1;
            $CFG_GLPI['notifications_mailing'] = 1;
            $CFG_GLPI['admin_email'] = 'watcher@example.org';
            \NotificationEventMailing::setMailer(new class (new NullTransport()) extends \GLPIMailer {
                public function send()
                {
                    throw new \RuntimeException('Immediate delivery unavailable');
                }
            });
            for ($pass = 0; $pass < 2; $pass++) {
                if ($expected_state === CronTask::STATE_ERROR) {
                    CronTask::launch(CronTask::MODE_INTERNAL, 0);
                } else {
                    CronTask::cronWatcher(new CronTask());
                }
            }
            $this->hasPhpLogRecordThatContains('Immediate delivery unavailable', 'error');
            $queued_alerts = (new \QueuedNotification())->find([
                'itemtype' => CronTask::class,
                'items_id' => $watcher->getID(),
                'recipient' => 'watcher@example.org',
                'event' => 'alert',
            ]);
            $this->assertCount(1, $queued_alerts);
            $this->assertStringContainsString('second_stopped_task', reset($queued_alerts)['body_text']);
            $this->assertTrue($other->getFromDB($other->getID()));
            $this->assertNull($other->fields['pending_alert_token']);
            $this->assertTrue($watcher->getFromDB($watcher->getID()));
            $this->assertNull($watcher->fields['pending_alert_token']);
            $this->assertSame($previous_errors + 1, $watcher->fields['error_count']);
            $this->assertSame($expected_state, $watcher->fields['state']);
            $this->assertSame($expected_state === CronTask::STATE_WAITING, CronTask::mustRunWebTasks());
            if ($expected_state === CronTask::STATE_ERROR) {
                // A task can still have a pending alert after the watcher's token was cleared.
                $DB->update(CronTask::getTable(), [
                    'pending_alert_token' => bin2hex(random_bytes(16)),
                ], ['id' => $other->getID()]);
                $this->assertTrue(CronTask::mustRunWebTasks());
                $DB->update(CronTask::getTable(), ['mode' => CronTask::MODE_EXTERNAL], ['id' => $watcher->getID()]);
                $this->assertFalse(CronTask::mustRunWebTasks());
                $DB->update(CronTask::getTable(), ['mode' => CronTask::MODE_INTERNAL], ['id' => $other->getID()]);
                $this->assertTrue(CronTask::mustRunWebTasks());
                \NotificationEventMailing::setMailer(new \GLPIMailer(new NullTransport()));
                CronTask::launch(CronTask::MODE_INTERNAL, 0);
                $this->assertTrue($other->getFromDB($other->getID()));
                $this->assertNull($other->fields['pending_alert_token']);
                $this->assertFalse(CronTask::mustRunWebTasks());
            }
        } finally {
            \NotificationEventMailing::setMailer(null);
            $CFG_GLPI = $config;
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testWebSchedulerRecoversALocalTaskWithAnExternalWatcher(): void
    {
        global $DB;

        $watcher = new CronTask();
        $this->assertTrue($watcher->getFromDBByCrit(['itemtype' => CronTask::class, 'name' => 'watcher']));
        $DB->update(CronTask::getTable(), ['state' => CronTask::STATE_DISABLE], ['mode' => CronTask::MODE_INTERNAL]);
        $DB->update(CronTask::getTable(), [
            'mode' => CronTask::MODE_EXTERNAL,
            'state' => CronTask::STATE_WAITING,
        ], ['id' => $watcher->getID()]);
        $task = $this->createItem(CronTask::class, [
            'itemtype' => CronTask::class,
            'name' => 'local_recovery',
            'frequency' => MINUTE_TIMESTAMP,
        ]);
        $token = bin2hex(random_bytes(16));
        $path = GLPI_LOCK_DIR . '/cron-' . $token . '.lock';
        $this->assertTrue(touch($path));
        try {
            $DB->update(CronTask::getTable(), [
                'mode' => CronTask::MODE_INTERNAL,
                'state' => CronTask::STATE_RUNNING,
                'run_token' => $token,
                'lastrun' => QueryFunction::dateSub(QueryFunction::now(), 2, 'HOUR'),
            ], ['id' => $task->getID()]);
            $this->assertTrue(CronTask::mustRunWebTasks());
            CronTask::launch(CronTask::MODE_INTERNAL, 0);
            $this->assertTrue($task->getFromDB($task->getID()));
            $this->assertSame(CronTask::STATE_WAITING, $task->fields['state']);
            $this->assertSame($token, $task->fields['pending_alert_token']);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public static function stateSearchCriterionProvider(): iterable
    {
        // A new criterion has an empty value, no state must be preselected
        yield ['', null];
        yield [(string) CronTask::STATE_DISABLE, CronTask::STATE_DISABLE];
        yield [(string) CronTask::STATE_WAITING, CronTask::STATE_WAITING];
    }

    #[DataProvider('stateSearchCriterionProvider')]
    public function testDisplayStateSearchCriterion(string $value, ?int $expected_selected): void
    {
        $this->login();

        // Same call as the one done by the search builder when the "Status" field is chosen
        ob_start();
        Search::displaySearchoption([
            'itemtype' => CronTask::class,
            'field'    => 4,
            'num'      => 0,
            'value'    => $value,
            'p'        => [],
        ]);
        $html = ob_get_clean();

        $options = (new Crawler($html))->filter('select[name="criteria[0][value]"] option');
        $this->assertSame(
            [(string) CronTask::STATE_DISABLE, (string) CronTask::STATE_WAITING],
            $options->each(static fn(Crawler $option) => $option->attr('value'))
        );
        $this->assertSame(
            $expected_selected === null ? [] : [(string) $expected_selected],
            $options->filter('[selected]')->each(static fn(Crawler $option) => $option->attr('value'))
        );
    }

    public function testSearchByState(): void
    {
        $this->login();

        $disabled = $this->createItem(CronTask::class, [
            'itemtype'  => CronTask::class,
            'name'      => 'test_search_disabled',
            'frequency' => MINUTE_TIMESTAMP,
            'state'     => CronTask::STATE_DISABLE,
        ]);
        $waiting = $this->createItem(CronTask::class, [
            'itemtype'  => CronTask::class,
            'name'      => 'test_search_waiting',
            'frequency' => MINUTE_TIMESTAMP,
            'state'     => CronTask::STATE_WAITING,
        ]);

        foreach ([CronTask::STATE_DISABLE => $disabled, CronTask::STATE_WAITING => $waiting] as $state => $expected) {
            $data = Search::getDatas(CronTask::class, [
                'criteria' => [
                    [
                        'field'      => 4,
                        'searchtype' => 'equals',
                        'value'      => (string) $state,
                    ],
                    [
                        'link'       => 'AND',
                        'field'      => 1,
                        'searchtype' => 'contains',
                        'value'      => 'test_search_',
                    ],
                ],
            ], [2]);

            $this->assertSame(1, $data['data']['totalcount']);
            $this->assertSame($expected->getID(), (int) $data['data']['rows'][0]['raw']['ITEM_CronTask_2']);
        }
    }
}
