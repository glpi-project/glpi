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

use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryIdentifier;
use Glpi\Error\ErrorHandler;
use Glpi\Event;
use Glpi\Security\SessionTracker;
use Safe\DateTime;
use Safe\Exceptions\FilesystemException;
use Safe\Exceptions\InfoException;

use function Safe\fclose;
use function Safe\fflush;
use function Safe\filemtime;
use function Safe\flock;
use function Safe\fopen;
use function Safe\fread;
use function Safe\fwrite;
use function Safe\glob;
use function Safe\ini_get;
use function Safe\pcntl_signal;
use function Safe\preg_match;
use function Safe\rmdir;
use function Safe\scandir;
use function Safe\strtotime;
use function Safe\unlink;

/**
 * CronTask class
 */
class CronTask extends CommonDBTM
{
    // From CommonDBTM
    public bool $dohistory                   = true;

    // Specific ones
    private static string $lockname = '';
    private float $timer           = 0.0;
    private ?string $run_token = null;
    /** @var resource|null */
    private $run_lock = null;
    private int $startlog        = 0;
    private int $volume          = 0;
    public static string $rightname        = 'config';

    /** The automatic action is disabled */
    public const STATE_DISABLE = 0;
    /** The automatic action is enabled and waiting to be run */
    public const STATE_WAITING = 1;
    /** The automatic action was started and hasn't returned to the waiting state yet */
    public const STATE_RUNNING = 2;
    /** @var int The automatic action has failed repeatedly on consecutive runs and needs manually reset */
    public const STATE_ERROR = 3;
    /** @var int The automatic action was aborted externally (SIGTERM) and will be automatically re-run as soon as possible */
    public const STATE_ABORTED = 4;

    /** @var int Maximum number of consecutive errors before considering that the task is in error state and needs administrator intervention */
    public const MAX_ERROR_COUNT = 5;

    /** The automatic action is run internally (run by GLPI via a hidden image src) */
    public const MODE_INTERNAL = 1;
    /** The automatic action is run with an external scheduler like cron or Task Scheduler */
    public const MODE_EXTERNAL = 2;

    /** @var int Not disabled */
    public const DISABLED_REASON_ENABLED = 0;
    /** @var int Disabled by task configuration */
    public const DISABLED_REASON_TASK_CONFIG = 1;
    /** @var int Disabled by system lock */
    public const DISABLED_REASON_SYSTEM_LOCK = 2;
    /** @var int Disabled because task belongs to a disabled plugin */
    public const DISABLED_REASON_PLUGIN_DISABLED = 3;

    public static function getForbiddenActionsForMenu()
    {
        return ['add'];
    }

    public function getForbiddenStandardMassiveAction()
    {
        $forbidden   = parent::getForbiddenStandardMassiveAction();
        $forbidden[] = 'delete';
        $forbidden[] = 'purge';
        $forbidden[] = 'restore';
        return $forbidden;
    }

    public static function getTypeName($nb = 0)
    {
        return _n('Automatic action', 'Automatic actions', $nb);
    }

    public static function getSectorizedDetails(): array
    {
        return ['config', self::class];
    }

    public function defineTabs($options = [])
    {
        $ong = [];
        $this->addDefaultFormTab($ong);
        $this->addImpactTab($ong, $options);
        $this->addStandardTab(CronTaskLog::class, $ong, $options);
        $this->addStandardTab(Log::class, $ong, $options);

        return $ong;
    }

    public static function canDelete(): bool
    {
        return false;
    }

    public function cleanDBonPurge()
    {
        global $DB;

        // Bulk delete (not deleteByCriteria()): a frequent task can accumulate huge log volumes,
        // and CronTaskLog has no children/history/delete() so skipping per-row lifecycle event.
        // `CronTaskLog::cleanOld()` do the same.
        $DB->delete(CronTaskLog::getTable(), ['crontasks_id' => $this->fields['id']]);
    }

    /**
     * Read a CronTask by its name
     *
     * Used by plugins to load its crontasks
     *
     * @param string $itemtype  itemtype of the crontask
     * @param string $name      name of the task
     *
     * @return bool true if succeed else false
     **/
    public function getFromDBbyName(string $itemtype, string $name): bool
    {
        $table = self::getTable();
        return $this->getFromDBByCrit([
            $table . '.name'      => $name,
            $table . '.itemtype'  => $itemtype,
        ]);
    }

    /**
     * Check if the task is disabled and the reason if so.
     *
     * @return int
     * @phpstan-return self::DISABLED_REASON_*
     **/
    public function isDisabled(): int
    {
        if ($this->fields['state'] === self::STATE_DISABLE) {
            return self::DISABLED_REASON_TASK_CONFIG;
        }

        if (
            is_file(GLPI_CRON_DIR . '/all.lock')
            || is_file(GLPI_CRON_DIR . '/' . $this->fields['name'] . '.lock')
        ) {
            // Global lock
            return self::DISABLED_REASON_SYSTEM_LOCK;
        }

        if (!($tab = isPluginItemType($this->fields['itemtype']))) {
            return self::DISABLED_REASON_ENABLED;
        }

        // Plugin case
        $plug = new Plugin();
        if (!$plug->isActivated($tab["plugin"])) {
            return self::DISABLED_REASON_PLUGIN_DISABLED;
        }
        return self::DISABLED_REASON_ENABLED;
    }

    /**
     * Get all itemtypes used
     *
     * @return string[]
     **/
    public static function getUsedItemtypes(): array
    {
        global $DB;

        $types = [];
        $iterator = $DB->request([
            'SELECT'          => ['itemtype'],
            'DISTINCT'        => true,
            'FROM'            => self::getTable(),
        ]);
        foreach ($iterator as $data) {
            $types[] = $data['itemtype'];
        }
        return $types;
    }

    /**
     * Signal handler callback
     *
     * @param int $signo Signal number
     * @since 9.1
     * @return void
     */
    public function signal(int $signo): void
    {
        if ($signo === SIGTERM) {
            pcntl_signal(SIGTERM, SIG_DFL);
            $this->handleAbnormalTermination();
        }
    }

    /**
     * Handle cases where the PHP process is terminated before a task is properly ended.
     *
     * This may happen if the CLI process receives a termination signal and the pcntl extension is not available, or if the shutdown function is triggered for any reason while the task is running.
     * @return void
     */
    private function handleAbnormalTermination(): void
    {
        if (!isset($_SESSION["glpicronuserrunning"])) {
            return;
        }

        // End of this task
        $this->abort();

        // End of this cron
        $_SESSION["glpicronuserrunning"] = '';
        self::release_lock();
        Toolbox::logInFile('cron', __('Action aborted') . "\n");
        if (isCommandLine()) {
            exit(); // @phpstan-ignore glpi.forbidExit (CLI context)
        }
    }

    /**
     * Start a task, timer, stat, log, ...
     *
     * @return bool : true if ok (not start by another)
     **/
    public function start(): bool
    {
        global $DB;

        if (!isset($this->fields['id']) || ($DB->isReplica())) {
            return false;
        }

        if (isCommandLine() && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, [$this, 'signal']);
        }
        // Shutdown handler will be used to catch unexpected PHP script execution ending (unrecoverable errors, uncaught errors, unexpected exit, etc).
        register_shutdown_function($this->handleAbnormalTermination(...));

        $run_token = bin2hex(random_bytes(16));
        // Publish the run only after taking its process-owned lock. A database
        // disconnect does not release it while the worker is still executing.
        $lock_path = self::getRunLockPath($run_token);
        try {
            $lock = fopen($lock_path, 'x+b');
        } catch (FilesystemException $e) {
            ErrorHandler::logCaughtException($e);
            return false;
        }
        try {
            flock($lock, LOCK_EX | LOCK_NB);
        } catch (FilesystemException) {
            fclose($lock);
            unlink($lock_path);
            return false;
        }
        $DB->update(
            self::getTable(),
            [
                'run_token' => $run_token,
                'state'  => self::STATE_RUNNING,
                'lastrun'   => QueryFunction::dateFormat(
                    expression: QueryFunction::now(),
                    format: '%Y-%m-%d %H:%i:00'
                ),
            ],
            [
                'id'  => $this->fields['id'],
                'NOT' => ['state' => self::STATE_RUNNING],
            ]
        );

        if ($DB->getAffectedRows() > 0) {
            $this->run_token = $run_token;
            $this->run_lock = $lock;
            $this->timer  = microtime(true);
            $this->volume = 0;
            $log = new CronTaskLog();
            // No gettext for log
            $txt = sprintf(
                '%1$s: %2$s',
                'Run mode',
                self::getModeName(isCommandLine() ? self::MODE_EXTERNAL
                : self::MODE_INTERNAL)
            );

            $this->startlog = $log->add([
                'crontasks_id'    => $this->fields['id'],
                'date'            => Session::getCurrentTime(),
                'content'         => $txt,
                'crontasklogs_id' => 0,
                'state'           => CronTaskLog::STATE_START,
                'volume'          => 0,
                'elapsed'         => 0,
            ]);
            try {
                fwrite($lock, $this->startlog . "\n");
                fflush($lock);
            } catch (FilesystemException $e) {
                ErrorHandler::logCaughtException($e);
            }
            return true;
        }
        fclose($lock);
        unlink($lock_path);
        return false;
    }

    private static function getRunLockPath(string $run_token): string
    {
        return GLPI_LOCK_DIR . '/cron-' . $run_token . '.lock';
    }

    /**
     * Set the currently proccessed volume of a running task
     *
     * @param int $volume
     *
     * @return void
     */
    public function setVolume(int $volume): void
    {
        $this->volume = $volume;
    }

    /**
     * Increase the currently processed volume of a running task
     *
     * @param int $volume
     *
     * @return void
     */
    public function addVolume(int $volume): void
    {
        $this->volume += $volume;
    }

    /**
     * Calculate the next run date of a task.
     *
     * In the case of a task that failed, an exponential backoff strategy is applied with some random jitter to avoid cases where many tasks are launched at the same time overloading an external system like a mail server which could potentially put them all back in a failed state.
     * The maximum delay is capped to 30 minutes to avoid too long delays before retrying a failed task.
     * @return DateTime
     * @see self::MAX_ERROR_COUNT
     * @see self::STATE_ERROR
     * @link https://en.wikipedia.org/wiki/Exponential_backoff
     * @link https://en.wikipedia.org/wiki/Thundering_herd_problem
     */
    private function calculateNextRunDateTime(): DateTime
    {
        $consecutive_errors = $this->fields['error_count'] ?? 0;

        if ($consecutive_errors === 0) {
            if ($this->fields['state'] === self::STATE_ABORTED) {
                // The task was aborted externally so it should be re-run as soon as possible, bypassing the normal scheduling
                $next_run = new DateTime();
            } else {
                // No error, normal scheduling
                $next_run = new DateTime($this->fields['lastrun'] ?? 'now');
                $next_run->modify('+' . $this->fields['frequency'] . ' seconds');
            }
            return $next_run;
        }

        return self::getRetryDateTime($consecutive_errors);
    }

    private static function getRetryDateTime(int $consecutive_errors): DateTime
    {
        $min_delay = 60; // 1 minute
        $max_delay = 60 * 30; // 30 minutes. 1 failure = 1 minute, 2 failures = 2 minutes, 3 failures = 4 minutes, 4 failures = 8 minutes, 5 failures = 16 minutes, more than 5 failures = 30 minutes
        $jitter = random_int(0, 2 * 60); // Random delay between 0 and 2 minutes in case multiple tasks failed for the same reason to avoid thundering herd effect

        $delay = min($min_delay * (2 ** $consecutive_errors) + $jitter, $max_delay);
        $next_run = new DateTime();
        $next_run->modify('+' . $delay . ' seconds');
        return $next_run;
    }

    /**
     * End a task, timer, stat, log, ...
     *
     * @param int|null $retcode
     * <ul>
     *    <li>&lt; 0: Need to run again</li>
     *    <li>0: Nothing to do</li>
     *   <li>&gt; 0: Ok</li>
     * </ul>
     * @param CronTaskLog::STATE_* $log_state
     *
     * @return bool : true if ok (not start by another)
     *
     * @since 9.5.5 Added parameter $log_state.
     *
     * @noinspection SuspiciousAssignmentsInspection
     */
    public function end(?int $retcode, int $log_state = CronTaskLog::STATE_STOP): bool
    {
        if (!isset($this->fields['id'])) {
            return false;
        }

        if (is_null($retcode) || $log_state === CronTaskLog::STATE_ERROR) {
            $this->fields['error_count'] = ($this->fields['error_count'] ?? 0) + 1;
        } else {
            $this->fields['error_count'] = 0;
        }

        if ($this->fields['error_count'] >= self::MAX_ERROR_COUNT) {
            $this->fields['state'] = self::STATE_ERROR;
        } elseif ($this->fields['state'] !== self::STATE_DISABLE) {
            $this->fields['state'] = self::STATE_WAITING;
        }

        return $this->updateAfterExecution($retcode, $log_state);
    }

    private function abort(): void
    {
        if (!isset($this->fields['id'])) {
            return;
        }

        $this->fields['state'] = self::STATE_ABORTED;

        $this->updateAfterExecution(null, CronTaskLog::STATE_STOP);
    }

    /**
     * @param int|null $retcode
     * @param int $log_state
     * @return bool
     * @noinspection SuspiciousAssignmentsInspection For the double assignment used for locale extractions.
     */
    private function updateAfterExecution(?int $retcode, int $log_state): bool
    {
        global $DB;

        if ($this->run_token === null || $this->run_lock === null) {
            return false;
        }

        $DB->update(
            self::getTable(),
            [
                'state'  => $this->fields['state'],
                'run_token' => null,
                'next_run' => $this->calculateNextRunDateTime()->format('Y-m-d H:i:s'),
                'error_count' => $this->fields['error_count'] ?? 0,
            ],
            [
                'id'     => $this->fields['id'],
                'state'  => self::STATE_RUNNING,
                'run_token' => $this->run_token,
            ]
        );

        $updated = $DB->getAffectedRows() > 0;
        fclose($this->run_lock);
        self::removeRunFile(self::getRunLockPath($this->run_token));
        $this->run_lock = null;
        $this->run_token = null;
        if ($updated) {
            // No gettext for log but add gettext line to be parsed for pot generation
            // order is important for insertion in english in the database
            if ($log_state === CronTaskLog::STATE_ERROR) {
                $content = __('Execution error');
                $content = 'Execution error';
            } elseif (is_null($retcode)) {
                $content = __('Action aborted');
                $content = 'Action aborted';
            } elseif ($retcode < 0) {
                $content = __('Action completed, partially processed');
                $content = 'Action completed, partially processed';
            } elseif ($retcode > 0) {
                $content = __('Action completed, fully processed');
                $content = 'Action completed, fully processed';
            } else {
                $content = __('Action completed, no processing required');
                $content = 'Action completed, no processing required';
            }

            $log = new CronTaskLog();
            $log->add(['crontasks_id'    => $this->fields['id'],
                'date'            => Session::getCurrentTime(),
                'content'         => $content,
                'crontasklogs_id' => $this->startlog,
                'state'           => $log_state,
                'volume'          => $this->volume,
                'elapsed'         => (microtime(true) - $this->timer),
            ]);
            return true;
        }
        return false;
    }

    /**
     * Add a log message for a running task
     *
     * @param string $content
     *
     * @return false|int Result from {@link CronTaskLog::add()}
     **/
    public function log(string $content): false|int
    {
        if (!isset($this->fields['id'])) {
            return false;
        }
        $log     = new CronTaskLog();
        $content = Toolbox::substr($content, 0, 200);
        return $log->add(['crontasks_id'    => $this->fields['id'],
            'date'            => Session::getCurrentTime(),
            'content'         => $content,
            'crontasklogs_id' => $this->startlog,
            'state'           => CronTaskLog::STATE_RUN,
            'volume'          => $this->volume,
            'elapsed'         => (microtime(true) - $this->timer),
        ]);
    }

    /**
     * read the first task which need to be run by cron
     *
     * @param int $mode >0 retrieve task configured for this mode
     *                      <0 retrieve task allowed for this mode (force, no time check)
     * @param string $name  one specify action
     *
     * @return bool false if no task to run
     **/
    public function getNeedToRun(int $mode = 0, string $name = ''): bool
    {
        global $DB;

        $hour_criteria = new QueryExpression('hour(curtime())');

        $itemtype_orwhere = [
            // Core crontasks
            [
                ['NOT' => ['itemtype' => ['LIKE', 'Plugin%']]],
                ['NOT' => ['itemtype' => ['LIKE', 'GlpiPlugin\\\\' . '%']]],
            ],
        ];
        foreach (Plugin::getPlugins() as $plug) {
            // Activated plugin tasks
            $itemtype_orwhere[] = [
                'OR' => [
                    ['itemtype' => ['LIKE', sprintf('Plugin%s', $plug) . '%']],
                    ['itemtype' => ['LIKE', sprintf('GlpiPlugin\\\\%s\\\\', $plug) . '%']],
                ],
            ];
        }

        $WHERE = [
            ['OR' => $itemtype_orwhere],
        ];

        if ($name) {
            $WHERE['name'] = $name;
        }

        // In force mode
        if ($mode < 0) {
            $WHERE['state'] = ['!=', self::STATE_RUNNING];
            $WHERE['allowmode'] = ['&', (int) $mode * -1];
        } else {
            $WHERE['state'] = self::STATE_WAITING;
            if ($mode > 0) {
                $WHERE['mode'] = $mode;
            }

            // Get system lock
            if (is_file(GLPI_CRON_DIR . '/all.lock')) {
                // Global lock
                return false;
            }
            $locks = [];
            foreach (glob(GLPI_CRON_DIR . '/*.lock') as $lock) {
                $reg = [];
                if (preg_match('!.*/(.*).lock$!', $lock, $reg)) {
                    $locks[] = $reg[1];
                }
            }
            if (count($locks)) {
                $WHERE[] = ['NOT' => ['name' => $locks]];
            }

            // Build query for next_run and allowed hour
            $WHERE[] = ['OR' => [
                ['AND' => [
                    ['hourmin'   => ['<', new QueryIdentifier('hourmax')]],
                    'hourmin'   => ['<=', $hour_criteria],
                    'hourmax'   => ['>', $hour_criteria],
                ],
                ],
                ['AND' => [
                    'hourmin'   => ['>', new QueryIdentifier('hourmax')],
                    'OR'        => [
                        'hourmin'   => ['<=', $hour_criteria],
                        'hourmax'   => ['>', $hour_criteria],
                    ],
                ],
                ],
            ],
            ];
            $WHERE[] = [
                'OR' => [
                    'lastrun'   => null,
                    new QueryExpression(QueryFunction::ifnull(QueryFunction::unixTimestamp(new QueryIdentifier('next_run')), new QueryExpression('0')) . ' <= ' . QueryFunction::unixTimestamp()),
                ],
            ];
        }

        $iterator = $DB->request([
            'SELECT' => [
                '*',
                QueryFunction::locate(
                    substring: 'Plugin',
                    expression: new QueryIdentifier('itemtype'),
                    alias: 'ISPLUGIN'
                ),
            ],
            'FROM'   => self::getTable(),
            'WHERE'  => $WHERE,
            // Core task before plugins
            'ORDER'  => [
                'ISPLUGIN',
                QueryFunction::unixTimestamp(new QueryIdentifier('next_run')),
            ],
        ]);

        if (count($iterator)) {
            $this->fields = $iterator->current();
            return true;
        }
        return false;
    }

    /**
     * Send a notification on task error.
     */
    private function sendNotificationOnError(): void
    {
        global $DB;

        $alert_iterator = $DB->request(
            [
                'FROM'      => 'glpi_alerts',
                'WHERE'     => [
                    'items_id' => $this->fields['id'],
                    'itemtype' => CronTask::class,
                    'date'     => ['>',
                        QueryFunction::dateSub(
                            date: QueryFunction::now(),
                            interval: 1,
                            interval_unit: 'DAY'
                        ),
                    ],
                ],
            ]
        );
        if ($alert_iterator->count() > 0) {
            // An alert has been sent within last day, so do not send a new one to not bother administrator
            return;
        }

        // Check if errors threshold is exceeded, and send a notification in this case.
        //
        // We check on last "$threshold * 2" runs as a task that works only half of the time
        // is not a normal behaviour.
        // For instance, if threshold is 5, then a task that fails 5 times on last 10 executions
        // will trigger a notification.
        $threshold = 5;

        $iterator = $DB->request(
            [
                'FROM'   => 'glpi_crontasklogs',
                'WHERE'  => [
                    'crontasks_id' => $this->fields['id'],
                    'state'        => [CronTaskLog::STATE_STOP, CronTaskLog::STATE_ERROR],
                ],
                'ORDER'  => 'id DESC',
                'LIMIT'  => $threshold * 2,
            ]
        );

        $error_count = 0;
        foreach ($iterator as $row) {
            if ($row['state'] === CronTaskLog::STATE_ERROR) {
                $error_count++;
            }
        }

        if ($error_count >= $threshold) {
            // No alert has been sent within last day, so we can send one without bothering administrator
            NotificationEvent::raiseEvent('alert', $this, ['items' => [$this->fields['id'] => $this->fields]]);

            // Delete existing outdated alerts
            $alert = new Alert();
            $alert->deleteByCriteria(['itemtype' => CronTask::class, 'items_id' => $this->fields['id']], true);

            // Create a new alert
            $alert->add(
                [
                    'type'     => Alert::THRESHOLD,
                    'itemtype' => CronTask::class,
                    'items_id' => $this->fields['id'],
                ]
            );
        }
    }

    public function showForm($ID, array $options = [])
    {
        if (!Config::canView() || !$this->getFromDB($ID)) {
            return false;
        }
        $options['candel'] = false;

        if (empty($this->fields['lastrun'])) {
            $next_run_display = __('As soon as possible');
        } else {
            $next = strtotime($this->fields['next_run'] ?? $this->fields['lastrun']);
            $h    = date('H', $next);
            $deb  = ($this->fields['hourmin'] < 10 ? "0" . $this->fields['hourmin']
                                                : $this->fields['hourmin']);
            $fin  = ($this->fields['hourmax'] < 10 ? "0" . $this->fields['hourmax']
                                                : $this->fields['hourmax']);

            if (
                ($deb < $fin)
                && ($h < $deb)
            ) {
                $next_run_display = date('Y-m-d', $next) . " $deb:00:00";
                $next = strtotime($next_run_display);
            } elseif (
                ($deb < $fin)
                    && ($h >= $this->fields['hourmax'])
            ) {
                $next_run_display = date('Y-m-d', $next + DAY_TIMESTAMP) . " $deb:00:00";
                $next = strtotime($next_run_display);
            }

            if (
                ($deb > $fin)
                && ($h < $deb)
                && ($h >= $fin)
            ) {
                $next_run_display = date('Y-m-d', $next) . " $deb:00:00";
                $next = strtotime($next_run_display);
            } else {
                $next_run_display = date("Y-m-d H:i:s", $next);
            }

            if ($next < time()) {
                $next_run_display = __('As soon as possible') . ' (' . Html::convDateTime($next_run_display) . ') ';
            } else {
                $next_run_display = Html::convDateTime($next_run_display);
            }
        }

        TemplateRenderer::getInstance()->display('pages/setup/crontask/crontask.html.twig', [
            'item' => $this,
            'params' => $options,
            'plugin_info' => isPluginItemType($this->fields["itemtype"]),
            'item_meta' => [
                'next_run_display' => $next_run_display ?? __('As soon as possible'),
                'param_description' => $this->getParameterDescription(),
            ],
        ]);
        return true;
    }

    /**
     * reset the next launch date => for a launch as soon as possible
     *
     * @return bool
     **/
    public function resetDate(): bool
    {
        if (!isset($this->fields['id'])) {
            return false;
        }
        return $this->update([
            'id'      => $this->fields['id'],
            'next_run' => 'NULL',
        ]);
    }

    /**
     * reset the current state
     *
     * @return bool
     **/
    public function resetState(): bool
    {
        if (!isset($this->fields['id'])) {
            return false;
        }
        return $this->update([
            'id'    => $this->fields['id'],
            'state' => self::STATE_WAITING,
        ]);
    }

    /**
     * Translate task description
     *
     * @param positive-int $id ID of the crontask
     *
     * @return string
     **/
    public function getDescription(int $id): string
    {
        if ($this->getID() !== $id) {
            $this->getFromDB($id);
        }

        $hook = [$this->fields['itemtype'], 'cronInfo'];
        if (is_callable($hook)) {
            $info = $hook($this->fields['name']);
        } else {
            $info = false;
        }

        return $info['description'] ?? $this->fields['name'];
    }

    /**
     * Translate task parameter description
     *
     * @return string
     **/
    public function getParameterDescription(): string
    {
        $hook = [$this->fields['itemtype'], 'cronInfo'];

        if (is_callable($hook)) {
            $info = $hook($this->fields['name']);
        } else {
            $info = false;
        }

        return $info['parameter'] ?? '';
    }

    /**
     * Translate state to string
     *
     * @param int $state
     * @phpstan-param self::STATE_* $state
     *
     * @return string
     **/
    public static function getStateName(int $state): string
    {
        return match ((int) $state) {
            self::STATE_RUNNING => __('Running'),
            self::STATE_WAITING => __('Scheduled'),
            self::STATE_DISABLE => __('Disabled'),
            default => '???',
        };
    }

    /**
     * Dropdown of state
     *
     * @param string  $name     select name
     * @param self::STATE_DISABLE|self::STATE_WAITING $value    default value
     * @param bool $display  display or get string
     *
     * @return string|int HTML output, or random part of dropdown ID.
     * @phpstan-return ($display is true ? int : string)
     **/
    public static function dropdownState(string $name, int $value = 0, bool $display = true): string|int
    {
        return Dropdown::showFromArray(
            $name,
            [
                self::STATE_DISABLE => __('Disabled'),
                self::STATE_WAITING => __('Scheduled'),
            ],
            [
                'value'   => $value,
                'display' => $display,
            ]
        );
    }

    /**
     * Translate Mode to string
     *
     * @param int $mode
     * @phpstan-param self::MODE_* $mode
     *
     * @return string
     **/
    public static function getModeName(int $mode): string
    {
        return match ((int) $mode) {
            self::MODE_INTERNAL => __('GLPI'),
            self::MODE_EXTERNAL => __('CLI'),
            default => '???',
        };
    }

    /**
     * Get a global database lock for cron
     *
     * @return bool
     **/
    private static function get_lock(): bool
    {
        global $DB;

        // Change name every hour in case of MySQL blocking (it happens)
        $name = "glpicron." . (int) (time() / HOUR_TIMESTAMP - 340000);

        if ($DB->getLock($name)) {
            self::$lockname = $name;
            return true;
        }

        return false;
    }

    /**
     * Release the global database lock
     **/
    private static function release_lock(): void
    {
        global $DB;

        if (self::$lockname) {
            $DB->releaseLock(self::$lockname);
            self::$lockname = '';
        }
    }

    /**
     * Launch the need cron tasks
     *
     * @param int $mode   (internal/external, <0 to force)
     * @param int $max    number of task to launch
     * @param string  $name   name of task to run
     *
     * @return string|bool the name of last task launched, or false if execution not available
     **/
    public static function launch(int $mode, int $max = 1, string $name = ''): bool|string
    {
        global $CFG_GLPI;

        // No cron in maintenance mode
        if (isset($CFG_GLPI['maintenance_mode']) && $CFG_GLPI['maintenance_mode']) {
            Toolbox::logInFile('cron', __('Maintenance mode enabled, running tasks is disabled') . "\n");
            return false;
        }

        $crontask = new self();
        $taskname = '';
        if (abs($mode) === self::MODE_EXTERNAL) {
            // If cron is launched in command line, and if memory is insufficient,
            // display a warning in the logs
            if (Toolbox::checkMemoryLimit() === 2) {
                Toolbox::logInFile('cron', __('A minimum of 64 Mio is commonly required for GLPI.') . "\n");
            }
            // If no task in CLI mode, call cron.php from command line is not really usefull ;)
            if (!countElementsInTable(self::getTable(), ['mode' => abs($mode)])) {
                Toolbox::logInFile(
                    'cron',
                    __('No task with Run mode = CLI, fix your tasks configuration') . "\n"
                );
            }
        }

        if (self::get_lock()) {
            try {
                // The scheduler can inspect its own workers' lock files even when the
                // watcher runs on a host with a different lock directory.
                $watcher = new self();
                if ($watcher->getFromDBByCrit([
                    'itemtype' => self::class,
                    'name' => 'watcher',
                    'state' => [self::STATE_WAITING, self::STATE_RUNNING],
                ])) {
                    self::recoverStoppedRuns(['OR' => [
                        ['mode' => abs($mode)],
                        ['id' => $watcher->getID()],
                    ]]);
                }
                // A stopped watcher cannot deliver the pending alerts for any task.
                if ($watcher->getFromDBByCrit([
                    'itemtype' => self::class,
                    'name' => 'watcher',
                    'state' => self::STATE_ERROR,
                ])) {
                    self::sendWatcherAlert($watcher);
                }
            } catch (Throwable $e) {
                ErrorHandler::logCaughtException($e);
                self::release_lock();
                return false;
            }
            for ($i = 1; $i <= $max; $i++) {
                $msgprefix = sprintf(
                    //TRANS: %1$s is mode (external or internal), %2$s is an order number,
                    __('%1$s #%2$s'),
                    abs($mode) === self::MODE_EXTERNAL ? __('External') : __('Internal'),
                    $i
                );
                if ($crontask->getNeedToRun($mode, $name)) {
                    $_SESSION["glpicronuserrunning"] = "cron_" . $crontask->fields['name'];
                    Session::loadEntity(0, true);
                    $_SESSION["glpigroups"]          = [];
                    $_SESSION["glpiname"]            = "cron";

                    $function = sprintf('%s::cron%s', $crontask->fields['itemtype'], $crontask->fields['name']);

                    if (is_callable($function)) {
                        if ($crontask->start()) { // Lock in DB + log start
                            $taskname = $crontask->fields['name'];

                            Toolbox::logInFile(
                                'cron',
                                sprintf(
                                    __('%1$s: %2$s'),
                                    $msgprefix,
                                    sprintf(__('%1$s %2$s') . "\n", __('Launch'), $crontask->fields['name'])
                                )
                            );
                            try {
                                $retcode = $function($crontask);
                            } catch (Throwable $e) {
                                ErrorHandler::logCaughtException($e);
                                ErrorHandler::displayCaughtExceptionMessage($e);
                                Toolbox::logInFile(
                                    'cron',
                                    sprintf(
                                        __('%1$s: %2$s'),
                                        $msgprefix,
                                        sprintf(
                                            __('Error during %s execution. Check in "%s" for more details.') . "\n",
                                            $crontask->fields['name'],
                                            GLPI_LOG_DIR . '/php-errors.log'
                                        )
                                    )
                                );
                                $retcode = null;
                                $crontask->end(null, CronTaskLog::STATE_ERROR);
                                $crontask->sendNotificationOnError();
                                continue;
                            }
                            $crontask->end($retcode); // Unlock in DB + log end
                        } else {
                            Toolbox::logInFile(
                                'cron',
                                sprintf(
                                    __('%1$s: %2$s'),
                                    $msgprefix,
                                    sprintf(__('%1$s %2$s') . "\n", __("Can't start"), $crontask->fields['name'])
                                )
                            );
                        }
                    } else {
                        $undefined_msg = sprintf(__('Undefined function %s (for cron)') . "\n", $function);
                        Toolbox::logInFile('php-errors', $undefined_msg);
                        Toolbox::logInFile(
                            'cron',
                            sprintf(
                                __('%1$s: %2$s'),
                                $msgprefix,
                                sprintf(__('%1$s %2$s') . "\n", __("Can't start"), $crontask->fields['name'])
                            ) . "\n" . $undefined_msg
                        );
                    }
                } elseif ($i === 1) {
                    $msgcron = sprintf(__('%1$s: %2$s'), $msgprefix, __('Nothing to launch'));
                    Toolbox::logInFile('cron', $msgcron . "\n");
                }
            }

            self::release_lock();
        } else {
            Toolbox::logInFile('cron', __("Can't get DB lock") . "\n");
        }

        return $taskname;
    }

    /**
     * Register new task for plugin (called by plugin during install)
     *
     * @param string  $itemtype  itemtype of the plugin object
     * @param string  $name      task name
     * @param int $frequency execution frequency
     * @param array   $options   optional options
     *       (state, mode, allowmode, hourmin, hourmax, logs_lifetime, param, comment)
     * @phpstan-param array{
     *   state?: CronTask::STATE_*,
     *   mode?: CronTask::MODE_*,
     *   allowmode?: int,
     *   hourmin?: int,
     *   hourmax?: int,
     *   logs_lifetime?: int,
     *   param?: int,
     *   comment?: string
     * } $options
     *
     * @return bool
     **/
    public static function register(string $itemtype, string $name, int $frequency, array $options = []): bool
    {
        // Check that hook exists
        if (!isPluginItemType($itemtype) && !class_exists($itemtype)) {
            return false;
        }

        $temp = new self();
        // Avoid duplicate entry
        if ($temp->getFromDBbyName($itemtype, $name)) {
            return false;
        }
        $input = [
            'itemtype'  => $itemtype,
            'name'      => $name,
            'allowmode' => self::MODE_INTERNAL | self::MODE_EXTERNAL,
            'frequency' => $frequency,
        ];

        $fields = ['allowmode', 'comment', 'hourmax', 'hourmin', 'logs_lifetime', 'mode', 'param', 'state'];
        foreach ($fields as $key) {
            if (isset($options[$key])) {
                $input[$key] = $options[$key];
            }
        }
        if (
            GLPI_SYSTEM_CRON
            && ($input['allowmode'] & self::MODE_EXTERNAL)
            && !isset($input['mode'])
        ) {
            // Downstream packages may provide a good system cron
            $input['mode'] = self::MODE_EXTERNAL;
        }
        return $temp->add($input);
    }

    /**
     * Unregister tasks for a plugin (call by glpi after uninstall)
     *
     * @param string $plugin Name of the plugin
     *
     * @return bool for success
     **/
    public static function unregister(string $plugin): bool
    {
        global $DB;

        if (empty($plugin)) {
            return false;
        }
        $temp = new CronTask();
        $ret  = true;

        $iterator = $DB->request([
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'OR' => [
                    ['itemtype' => ['LIKE', sprintf('Plugin%s', $plugin) . '%']],
                    ['itemtype' => ['LIKE', sprintf('GlpiPlugin\\\\%s\\\\', $plugin) . '%']],
                ],
            ],
        ]);

        foreach ($iterator as $data) {
            if (!$temp->delete($data)) {
                $ret = false;
            }
        }

        return $ret;
    }

    /**
     * Display statistics of a task
     *
     * @return void
     **/
    public function showStatistics(): void
    {
        global $DB;

        $nbstart = countElementsInTable(
            'glpi_crontasklogs',
            ['crontasks_id' => $this->fields['id'],
                'state'        => CronTaskLog::STATE_START,
            ]
        );
        $nbstop  = countElementsInTable(
            'glpi_crontasklogs',
            ['crontasks_id' => $this->fields['id'],
                'state'        => CronTaskLog::STATE_STOP,
            ]
        );
        $nberror = countElementsInTable(
            'glpi_crontasklogs',
            ['crontasks_id' => $this->fields['id'],
                'state'        => CronTaskLog::STATE_ERROR,
            ]
        );

        $stats = [
            'runs' => [
                'starts'    => $nbstart,
                'stops'     => $nbstop,
                'errors'    => $nberror,
            ],
            'datemin'       => 0,
            'elapsedmin'    => 0,
            'elapsedmax'    => 0,
            'elapsedavg'    => 0,
            'elapsedtot'    => 0,
            'volmin'        => 0,
            'volmax'        => 0,
            'volavg'        => 0,
            'voltot'        => 0,
        ];

        if ($nbstop) {
            $data = $DB->request([
                'SELECT' => [
                    'MIN' => [
                        'date AS datemin',
                        'elapsed AS elapsedmin',
                        'volume AS volmin',
                    ],
                    'MAX' => [
                        'elapsed AS elapsedmax',
                        'volume AS volmax',
                    ],
                    'SUM' => [
                        'elapsed AS elapsedtot',
                        'volume AS voltot',
                    ],
                    'AVG' => [
                        'elapsed AS elapsedavg',
                        'volume AS volavg',
                    ],
                ],
                'FROM'   => CronTaskLog::getTable(),
                'WHERE'  => [
                    'crontasks_id' => $this->fields['id'],
                    'state'        => CronTaskLog::STATE_STOP,
                ],
            ])->current();

            $stats['datemin'] = $data['datemin'];
            $stats['elapsedmin'] = $data['elapsedmin'];
            $stats['elapsedmax'] = $data['elapsedmax'];
            $stats['elapsedavg'] = $data['elapsedavg'];
            $stats['elapsedtot'] = $data['elapsedtot'];

            if ($data['voltot'] > 0) {
                $stats['volmin'] = $data['volmin'];
                $stats['volmax'] = $data['volmax'];
                $stats['volavg'] = $data['volavg'];
                $stats['voltot'] = $data['voltot'];
            }
        }

        TemplateRenderer::getInstance()->display('pages/setup/crontask/statistics.html.twig', [
            'stats' => $stats,
        ]);
    }

    /**
     * Display list of a runned tasks
     *
     * @return void
     **/
    public function showHistory(): void
    {
        global $DB;

        if (isset($_GET["crontasklogs_id"]) && $_GET["crontasklogs_id"]) {
            $this->showHistoryDetail($_GET["crontasklogs_id"]);
            return;
        }

        $start = (int) ($_GET["start"] ?? 0);

        $criteria = [
            'FROM'   => 'glpi_crontasklogs',
            'WHERE'  => [
                'crontasks_id' => $this->fields['id'],
                'state'        => [CronTaskLog::STATE_STOP, CronTaskLog::STATE_ERROR],
            ],
            'ORDER'  => 'id DESC',
            'START'  => $start,
            'LIMIT'  => (int) $_SESSION['glpilist_limit'],
        ];
        $iterator = $DB->request($criteria);
        $count_criteria = $criteria;
        unset($count_criteria['START'], $count_criteria['LIMIT']);
        $count_criteria['COUNT'] = 'cpt';
        $total_count = $DB->request($count_criteria)->current()['cpt'];

        $entries = [];
        foreach ($iterator as $data) {
            $entries[] = [
                'itemtype' => CronTaskLog::class,
                'id'       => $data['id'],
                'date'     => sprintf(
                    '<button type="button" class="btn-as-link" data-glpi-reload-tab="crontasklogs_id=%s">%s</button>',
                    (int) $data['crontasklogs_id'],
                    htmlescape(Html::convDateTime($data['date']))
                ),
                'elapsed'  => $data['elapsed'],
                'volume'   => $data['volume'],
                'content'  => $data['content'],
            ];
        }

        TemplateRenderer::getInstance()->display('components/datatable.html.twig', [
            'start' => $start,
            'limit' => $_SESSION['glpilist_limit'],
            'is_tab' => true,
            'nofilter' => true,
            'columns' => [
                'date' => _n('Date', 'Dates', 1),
                'elapsed' => __('Total duration'),
                'volume' => _x('quantity', 'Number'),
                'content' => __('Description'),
            ],
            'formatters' => [
                'date' => 'raw_html',
                'elapsed' => 'duration',
                'volume' => 'integer',
            ],
            'entries' => $entries,
            'total_number' => $total_count,
            'showmassiveactions' => false,
        ]);
    }

    /**
     * Display detail of a ran task
     *
     * @param int $logid crontasklogs_id
     *
     * @return void
     **/
    public function showHistoryDetail(int $logid): void
    {
        global $DB;

        echo TemplateRenderer::getInstance()->renderFromStringTemplate(<<<TWIG
            <div class="my-2 text-center">
                <button type="button" class="btn btn-outline-secondary" data-glpi-reload-tab="crontasklogs_id=0">
                    {{ msg }}
                </button>
            </div>
TWIG, ['msg' => __('Last run list')]);


        $iterator = $DB->request([
            'FROM'   => 'glpi_crontasklogs',
            'WHERE'  => [
                'OR' => [
                    'id'              => $logid,
                    'crontasklogs_id' => $logid,
                ],
            ],
            'ORDER'  => 'id ASC',
        ]);

        $first = true;
        $entries = [];
        foreach ($iterator as $data) {
            $content = $data['content'];
            switch ($data['state']) {
                case CronTaskLog::STATE_START:
                    $state = __('Start');
                    // Pass content to gettext
                    // implode (Run mode: XXX)
                    $list = explode(':', $data['content']);
                    if (count($list) === 2) {
                        $content = sprintf('%1$s: %2$s', __($list[0]), $list[1]);
                    }
                    break;
                case CronTaskLog::STATE_STOP:
                    $state = __('End');
                    // Pass content to gettext
                    $content = __($data['content']);
                    break;
                case CronTaskLog::STATE_ERROR:
                    $state = _n('Error', 'Errors', 1);
                    // Pass content to gettext
                    $content = __($data['content']);
                    break;
                default:
                    $state = __('Running');
                    // Pass content to gettext
                    $content = __($data['content']);
            }

            $entries[] = [
                'itemtype' => CronTaskLog::class,
                'id'       => $data['id'],
                'date'     => $first ? $data['date'] : '',
                'state'   => $state,
                'elapsed'  => $data['elapsed'],
                'volume'   => $data['volume'],
                'content'  => $content,
            ];
            $first = false;
        }

        TemplateRenderer::getInstance()->display('components/datatable.html.twig', [
            'is_tab' => true,
            'nofilter' => true,
            'columns' => [
                'date' => _n('Date', 'Dates', 1),
                'state' => __('Status'),
                'elapsed' => __('Duration'),
                'volume' => _x('quantity', 'Number'),
                'content' => __('Description'),
            ],
            'formatters' => [
                'date' => 'datetime',
                'elapsed' => 'duration',
                'volume' => 'integer',
            ],
            'entries' => $entries,
            'total_number' => count($entries),
            'showmassiveactions' => false,
        ]);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $options['display'] = false;
        switch ($field) {
            case 'mode':
                $options['value']         = $values[$field];
                $tab = [
                    self::MODE_INTERNAL => self::getModeName(self::MODE_INTERNAL),
                    self::MODE_EXTERNAL => self::getModeName(self::MODE_EXTERNAL),
                ];
                return Dropdown::showFromArray($name, $tab, $options);

            case 'state':
                // Do not cast the value: an empty criterion value must not select the "Disabled" state
                $options['value'] = $values[$field];
                $tab = [
                    self::STATE_DISABLE => self::getStateName(self::STATE_DISABLE),
                    self::STATE_WAITING => self::getStateName(self::STATE_WAITING),
                ];
                // `display` is disabled, so the HTML string is returned
                return (string) Dropdown::showFromArray($name, $tab, $options);
        }

        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        return match ($field) {
            'mode' => htmlescape(self::getModeName($values[$field])),
            'state' => htmlescape(self::getStateName($values[$field])),
            default => parent::getSpecificValueToDisplay($field, $values, $options),
        };
    }

    public function getSpecificMassiveActions($checkitem = null)
    {
        $isadmin = static::canUpdate();
        $actions = parent::getSpecificMassiveActions($checkitem);

        if ($isadmin) {
            $actions[self::class . MassiveAction::CLASS_ACTION_SEPARATOR . 'reset'] = __s('Reset last run');
        }
        return $actions;
    }

    public static function processMassiveActionsForOneItemtype(
        MassiveAction $ma,
        CommonDBTM $item,
        array $ids
    ) {
        /** @var CronTask $item */
        switch ($ma->getAction()) {
            case 'reset':
                foreach ($ids as $key) {
                    if (Config::canUpdate()) {
                        if ($item->getFromDB($key)) {
                            if ($item->resetDate()) {
                                $ma->itemDone($item::class, $key, MassiveAction::ACTION_OK);
                            } else {
                                $ma->itemDone($item::class, $key, MassiveAction::ACTION_KO);
                                $ma->addMessage($item->getErrorMessage(ERROR_ON_ACTION));
                            }
                        } else {
                            $ma->itemDone($item::class, $key, MassiveAction::ACTION_KO);
                            $ma->addMessage($item->getErrorMessage(ERROR_NOT_FOUND));
                        }
                    } else {
                        $ma->itemDone($item::class, $key, MassiveAction::ACTION_NORIGHT);
                        $ma->addMessage($item->getErrorMessage(ERROR_RIGHT));
                    }
                }
                return;
        }
        parent::processMassiveActionsForOneItemtype($ma, $item, $ids);
    }

    public function rawSearchOptions()
    {
        global $DB;

        $tab = [];

        $tab[] = [
            'id'                 => 'common',
            'name'               => __('Characteristics'),
        ];

        $tab[] = [
            'id'                 => '1',
            'table'              => self::getTable(),
            'field'              => 'name',
            'name'               => __('Name'),
            'datatype'           => 'itemlink',
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => '2',
            'table'              => self::getTable(),
            'field'              => 'id',
            'name'               => __('ID'),
            'massiveaction'      => false,
            'datatype'           => 'number',
        ];

        $tab[] = [
            'id'                 => '3',
            'table'              => self::getTable(),
            'field'              => 'description',
            'name'               => __('Description'),
            'nosearch'           => true,
            'nosort'             => true,
            'massiveaction'      => false,
            'datatype'           => 'text',
            'computation'        => $DB::quoteName('TABLE.id'), // Virtual data
        ];

        $tab[] = [
            'id'                 => '4',
            'table'              => self::getTable(),
            'field'              => 'state',
            'name'               => __('Status'),
            'searchtype'         => ['equals', 'notequals'],
            'datatype'           => 'specific',
        ];

        $tab[] = [
            'id'                 => '5',
            'table'              => self::getTable(),
            'field'              => 'mode',
            'name'               => __('Run mode'),
            'datatype'           => 'specific',
            'searchtype'         => ['equals', 'notequals'],
        ];

        $tab[] = [
            'id'                 => '6',
            'table'              => self::getTable(),
            'field'              => 'frequency',
            'name'               => __('Run frequency'),
            'datatype'           => 'timestamp',
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => '7',
            'table'              => self::getTable(),
            'field'              => 'lastrun',
            'name'               => __('Last run'),
            'datatype'           => 'datetime',
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => '8',
            'table'              => self::getTable(),
            'field'              => 'itemtype',
            'name'               => __('Item type'),
            'massiveaction'      => false,
            'datatype'           => 'itemtypename',
            'types'              => self::getUsedItemtypes(),
        ];

        $tab[] = [
            'id'                 => '16',
            'table'              => self::getTable(),
            'field'              => 'comment',
            'name'               => _n('Comment', 'Comments', Session::getPluralNumber()),
            'datatype'           => 'text',
        ];

        $tab[] = [
            'id'                 => '17',
            'table'              => self::getTable(),
            'field'              => 'hourmin',
            'name'               => __('Begin hour of run period'),
            'datatype'           => 'integer',
            'min'                => 0,
            'max'                => 24,
        ];

        $tab[] = [
            'id'                 => '18',
            'table'              => self::getTable(),
            'field'              => 'hourmax',
            'name'               => __('End hour of run period'),
            'datatype'           => 'integer',
            'min'                => 0,
            'max'                => 24,
        ];

        $tab[] = [
            'id'                 => '19',
            'table'              => self::getTable(),
            'field'              => 'logs_lifetime',
            'name'               => __('Number of days this action logs are stored'),
            'datatype'           => 'integer',
            'min'                => 10,
            'max'                => 360,
            'step'               => 10,
            'toadd'              => [
                '0'                  => 'Infinite',
            ],
        ];

        $tab[] = [
            'id'                 => '20',
            'table'              => self::getTable(),
            'field'              => 'date_mod',
            'name'               => __('Last update'),
            'datatype'           => 'datetime',
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => '121',
            'table'              => self::getTable(),
            'field'              => 'date_creation',
            'name'               => __('Creation date'),
            'datatype'           => 'datetime',
            'massiveaction'      => false,
        ];

        return $tab;
    }

    /**
     * Garbage collector for expired file session
     *
     * @param CronTask $task for log
     *
     * @return int
     * @used-by self
     **/
    public static function cronSession(self $task): int
    {
        global $DB, $CFG_GLPI;

        // max time to keep the file session
        try {
            $maxlifetime = (int) ini_get('session.gc_maxlifetime');
        } catch (InfoException) {
            $maxlifetime = 0;
        }
        if ($maxlifetime === 0) {
            $maxlifetime = WEEK_TIMESTAMP;
        }
        $nb = 0;
        foreach (glob(GLPI_SESSION_DIR . "/sess_*") as $filename) {
            if ((filemtime($filename) + $maxlifetime) < time()) {
                // Delete session file if not delete before
                try {
                    @unlink($filename);
                    ++$nb;
                } catch (FilesystemException $e) {
                    //empty catch
                }
            }
        }
        SessionTracker::revokeSessionsByAge($maxlifetime);

        // Clean expired remember me tokens
        $DB->delete('glpi_usertokens', [
            'type' => 'rememberme',
            'date_expiration' => ['<=', date('Y-m-d H:i:s')],
        ]);

        $task->setVolume($nb);
        if ($nb) {
            //TRANS: % %1$d is a number, %2$s is a number of seconds
            $task->log(sprintf(
                _n(
                    'Clean %1$d session file created since more than %2$s seconds',
                    'Clean %1$d session files created since more than %2$s seconds',
                    $nb
                ) . "\n",
                $nb,
                $maxlifetime
            ));
            return 1;
        }

        return 0;
    }

    /**
     * Circular logs
     *
     * @since 0.85
     *
     * @param self $task for log
     *
     * @return int
     * @used-by self
     **/
    public static function cronCircularlogs(self $task): int
    {
        $actionCode = 0; // by default
        $error      = false;
        $task->setVolume(0); // start with zero

        // compute date in the past for the archived log to be deleted
        $firstdate = date("Ymd", time() - ($task->fields['param'] * DAY_TIMESTAMP)); // compute current date - param as days and format it like YYYYMMDD

        // first look for bak to delete
        $dir       = GLPI_LOG_DIR . "/*.bak";
        $findfiles = glob($dir);
        foreach ($findfiles as $file) {
            $shortfile = str_replace(GLPI_LOG_DIR . '/', '', $file);
            // now depending on the format of the name we delete the file (for aging archives) or rename it (will add Ymd.log to the end of the file)
            $match = null;
            if (preg_match('/.+[.]log[.](\\d{8})[.]bak$/', $file, $match) > 0) {
                if ($match[1] < $firstdate) {
                    $task->addVolume(1);
                    try {
                        unlink($file);
                        $task->log(sprintf(__('Deletion of archived log file: %s'), $shortfile));
                        $actionCode = 1;
                    } catch (FilesystemException $e) {
                        $task->log(sprintf(__('Unable to delete archived log file: %s'), $shortfile));
                        $error = true;
                    }
                }
            }
        }

        // second look for log to archive
        $dir       = GLPI_LOG_DIR . "/*.log";
        $findfiles = glob($dir);
        foreach ($findfiles as $file) {
            $shortfile    = str_replace(GLPI_LOG_DIR . '/', '', $file);
            // rename the file
            $newfilename  = $file . "." . date("Ymd", time()) . ".bak"; // will add to filename a string with format YYYYMMDD (= current date)
            $shortnewfile = str_replace(GLPI_LOG_DIR . '/', '', $newfilename);

            $task->addVolume(1);
            if (!file_exists($newfilename) && rename($file, $newfilename)) { // @phpstan-ignore theCodingMachineSafe.function
                $task->log(sprintf(__('Archiving log file: %1$s to %2$s'), $shortfile, $shortnewfile));
                $actionCode = 1;
            } else {
                $task->log(sprintf(
                    __('Unable to archive log file: %1$s. %2$s already exists. Wait till next day.'),
                    $shortfile,
                    $shortnewfile
                ));
                $error = true;
            }
        }

        if ($error) {
            return -1;
        }
        return $actionCode;
    }

    /**
     * Garbage collector for cleaning graph files
     *
     * @param self $task for log
     *
     * @return int
     * @used-by self
     **/
    public static function cronGraph(self $task): int
    {
        // max time to keep the file session
        $maxlifetime = HOUR_TIMESTAMP;
        $nb          = 0;
        foreach (glob(GLPI_GRAPH_DIR . "/*") as $filename) {
            if (basename($filename) === "remove.txt" && is_dir(GLPI_ROOT . '/.git')) {
                continue;
            }
            if ((filemtime($filename) + $maxlifetime) < time()) {
                try {
                    @unlink($filename);
                    ++$nb;
                } catch (FilesystemException $e) {
                    //empty catch
                }
            }
        }

        $task->setVolume($nb);
        if ($nb) {
            $task->log(sprintf(
                _n(
                    'Clean %1$d graph file created since more than %2$s seconds',
                    'Clean %1$d graph files created since more than %2$s seconds',
                    $nb
                ) . "\n",
                $nb,
                $maxlifetime
            ));
            return 1;
        }

        return 0;
    }

    /**
     * Garbage collector for cleaning tmp files
     *
     * @param self $task for log
     *
     * @return int
     * @used-by self
     **/
    public static function cronTemp(self $task): int
    {
        // max time to keep the file session
        $maxlifetime = HOUR_TIMESTAMP;
        $nb          = 0;

        $dir = new RecursiveDirectoryIterator(GLPI_TMP_DIR, RecursiveDirectoryIterator::SKIP_DOTS);
        $files = new RecursiveIteratorIterator(
            $dir,
            RecursiveIteratorIterator::CHILD_FIRST
        );

        // first step unlink only file if needed
        foreach ($files as $filename) {
            if (basename($filename) === ".gitkeep") {
                continue;
            }

            if (
                is_file($filename) && is_writable($filename)
                && (filemtime($filename) + $maxlifetime) < time()
            ) {
                try {
                    @unlink($filename);
                    ++$nb;
                } catch (FilesystemException $e) {
                    //empty catch
                }
            }

            if (
                is_dir($filename) && is_readable($filename)
                // be sure that the directory is empty
                && count(scandir($filename)) === 2
            ) {
                try {
                    @rmdir($filename);
                    ++$nb;
                } catch (FilesystemException $e) {
                    //empty catch
                }
            }
        }

        $task->setVolume($nb);
        if ($nb) {
            $task->log(sprintf(
                _n(
                    'Clean %1$d temporary file created since more than %2$s seconds',
                    'Clean %1$d temporary files created since more than %2$s seconds',
                    $nb
                ) . "\n",
                $nb,
                $maxlifetime
            ));
            return 1;
        }

        return 0;
    }

    /**
     * Clean log cron function
     *
     * @param self $task
     *
     * @return int
     * @used-by self
     **/
    public static function cronLogs(self $task): int
    {
        global $DB;

        $vol = 0;

        // Expire Event Log
        if ($task->fields['param'] > 0) {
            $vol += Event::cleanOld($task->fields['param']);
        }

        $crontasks = $DB->request(['FROM' => self::getTable()]);
        foreach ($crontasks as $data) {
            if ($data['logs_lifetime'] > 0) {
                $vol += CronTaskLog::cleanOld($data['id'], $data['logs_lifetime']);
            }
        }
        $task->setVolume($vol);
        return ($vol > 0 ? 1 : 0);
    }

    /**
     * Cron job to check if a new version is available
     *
     * @param self $task for log
     *
     * @return int
     * @used-by self
     **/
    public static function cronCheckUpdate(self $task): int
    {
        $result = Toolbox::checkNewVersionAvailable();
        $task->log($result);

        return 1;
    }

    /**
     * Get criteria to identify crontasks that may be dead.
     * This includes tasks running more than twice as long as their frequency or over 2 hours.
     * @return DBmysqlIterator
     */
    public static function getZombieCronTasks(): DBmysqlIterator
    {
        global $DB;
        return $DB->request([
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'state'  => self::STATE_RUNNING,
                'OR'     => [
                    new QueryExpression(QueryFunction::unixTimestamp(new QueryIdentifier('lastrun')) . ' + 2 * '
                        . $DB::quoteName('frequency') . ' < ' . QueryFunction::unixTimestamp()),
                    new QueryExpression(QueryFunction::unixTimestamp(new QueryIdentifier('lastrun')) . ' + 2 * '
                        . HOUR_TIMESTAMP . ' < ' . QueryFunction::unixTimestamp()),
                ],
            ],
        ]);
    }

    /**
     * Check zombie crontask
     *
     * @param CronTask $task for log
     *
     * @return int
     * @used-by self
     **/
    public static function cronWatcher(self $task): int
    {
        self::recoverStoppedRuns();
        $crontasks = [];
        foreach (self::getZombieCronTasks() as $data) {
            $crontasks[$data['id']] = $data;
        }
        $task = new self();
        if ($task->getFromDBByCrit(['itemtype' => self::class, 'name' => 'watcher'])) {
            self::sendWatcherAlert($task, $crontasks);
        }

        self::removeAbandonedRunFiles();
        return 1;
    }

    /**
     * @param array<int|string, array<string, mixed>> $crontasks Task rows indexed by their IDs
     */
    private static function sendWatcherAlert(self $watcher, array $crontasks = []): void
    {
        global $DB;

        foreach ($DB->request([
            'FROM' => self::getTable(),
            'WHERE' => ['NOT' => ['pending_alert_token' => null]],
        ]) as $data) {
            $crontasks[$data['id']] = $data;
        }
        if ($crontasks === []) {
            return;
        }

        $pending_tokens = array_filter(array_column($crontasks, 'pending_alert_token'));
        try {
            if (NotificationEvent::raiseEvent('alert', $watcher, [
                'items' => $crontasks,
                'require_delivery' => $pending_tokens !== [],
            ])) {
                if ($pending_tokens !== []) {
                    $DB->update(self::getTable(), ['pending_alert_token' => null], [
                        'pending_alert_token' => array_values($pending_tokens),
                    ]);
                }
                $watcher->addVolume(1);
            }
        } catch (Throwable $e) {
            ErrorHandler::logCaughtException($e);
        }
    }

    /** @return array<int|string, mixed> */
    private static function getStaleRunCriteria(): array
    {
        return [
            'state' => self::STATE_RUNNING,
            'NOT' => ['run_token' => null],
            new QueryExpression('UNIX_TIMESTAMP(lastrun) + 10 * frequency < UNIX_TIMESTAMP()'),
            'lastrun' => ['<', QueryFunction::dateSub(QueryFunction::now(), 1, 'HOUR')],
        ];
    }

    /** @param array<string, mixed> $scope Additional restrictions for scheduler recovery */
    private static function recoverStoppedRuns(array $scope = []): void
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => ['id', 'itemtype', 'name', 'error_count', 'run_token'],
            'FROM'   => self::getTable(),
            'WHERE'  => self::getStaleRunCriteria() + $scope,
        ]);
        foreach ($iterator as $data) {
            // A missing lock file is ambiguous (e.g. a worker on another host).
            // Only an existing run file that is no longer locked proves the worker stopped.
            if (!is_string($data['run_token']) || !preg_match('/^[a-f0-9]{32}$/D', $data['run_token'])) {
                continue;
            }
            $lock_path = self::getRunLockPath($data['run_token']);
            $run_log = self::readReleasedRunFile($lock_path);
            if ($run_log === null) {
                continue;
            }
            $error_count = $data['error_count'] + 1;
            $DB->beginTransaction();
            try {
                $DB->update(self::getTable(), [
                    'state'       => $error_count >= self::MAX_ERROR_COUNT ? self::STATE_ERROR : self::STATE_WAITING,
                    'error_count' => $error_count,
                    'next_run'    => self::getRetryDateTime($error_count)->format('Y-m-d H:i:s'),
                    'run_token'   => null,
                    'pending_alert_token' => $data['run_token'],
                ], [
                    'id'        => $data['id'],
                    'state'     => self::STATE_RUNNING,
                    'run_token' => $data['run_token'],
                ]);
                $recovered = $DB->getAffectedRows() > 0;
                if ($recovered) {
                    $start_id = preg_match('/^[1-9][0-9]*\n$/D', $run_log) ? (int) $run_log : 0;
                    if ($start_id && !countElementsInTable(CronTaskLog::getTable(), [
                        'id' => $start_id,
                        'crontasks_id' => $data['id'],
                        'state' => CronTaskLog::STATE_START,
                    ])) {
                        $start_id = 0;
                    }
                    // Register the history message for translation and store it in English.
                    __('Execution interrupted');
                    $DB->insert(CronTaskLog::getTable(), [
                        'crontasks_id' => $data['id'],
                        'crontasklogs_id' => $start_id,
                        'date' => Session::getCurrentTime(),
                        'state' => CronTaskLog::STATE_ERROR,
                        'elapsed' => 0,
                        'volume' => 0,
                        'content' => 'Execution interrupted',
                    ]);
                    if (!$start_id) {
                        // A worker may have stopped before publishing its start log.
                        $failure_id = $DB->insertId();
                        $DB->update(CronTaskLog::getTable(), ['crontasklogs_id' => $failure_id], ['id' => $failure_id]);
                    }
                    Event::log(
                        $data['id'],
                        self::class,
                        5,
                        'Configuration',
                        sprintf(__('Task "%s" unlocked.'), $data['itemtype'] . '::' . $data['name'])
                    );
                }
                $DB->commit();
            } catch (Throwable $e) {
                try {
                    $DB->rollBack();
                } catch (Throwable $rollback_error) {
                    ErrorHandler::logCaughtException($rollback_error);
                }
                throw $e;
            }
            if ($recovered) {
                self::removeRunFile($lock_path);
            }
        }
    }

    private static function readReleasedRunFile(string $path): ?string
    {
        try {
            $lock = @fopen($path, 'rb');
            try {
                flock($lock, LOCK_SH | LOCK_NB);
                return fread($lock, 32);
            } finally {
                fclose($lock);
            }
        } catch (FilesystemException) {
            return null;
        }
    }

    private static function removeAbandonedRunFiles(): void
    {
        global $DB;

        foreach (glob(GLPI_LOCK_DIR . '/cron-*.lock') as $path) {
            if (!preg_match('/^cron-([a-f0-9]{32})\.lock$/D', basename($path), $matches)) {
                continue;
            }
            try {
                // A worker creates its run file just before it takes the lock.
                $recent = filemtime($path) > time() - HOUR_TIMESTAMP;
            } catch (FilesystemException) {
                continue;
            }
            if ($recent || self::readReleasedRunFile($path) === null) {
                continue;
            }
            if (!$DB->request([
                'SELECT' => ['id'],
                'FROM' => self::getTable(),
                'WHERE' => ['run_token' => $matches[1], 'state' => self::STATE_RUNNING],
                'LIMIT' => 1,
            ])->count()) {
                self::removeRunFile($path);
            }
        }
    }

    private static function removeRunFile(string $path): void
    {
        try {
            unlink($path);
        } catch (FilesystemException $e) {
            if (is_file($path)) {
                ErrorHandler::logCaughtException($e);
            }
        }
    }

    /**
     * get Cron description parameter for this class
     *
     * @param string $name name of the task
     *
     * @return array{description?: string, parameter?: string}
     **/
    public static function cronInfo(string $name): array
    {
        return match ($name) {
            'checkupdate' => [
                'description' => __('Check for new updates'),
            ],
            'logs'        => [
                'description' => __('Clean old logs'),
                'parameter'   => __('System logs retention period (in days, 0 for infinite)'),
            ],
            'session'     => [
                'description' => __('Clean expired sessions'),
            ],
            'graph'       => [
                'description' => __('Clean generated graphics'),
            ],
            'temp'        => [
                'description' => __('Clean temporary files'),
            ],
            'watcher'     => [
                'description' => __('Monitoring of automatic actions'),
            ],
            'circularlogs' => [
                'description' => __("Archives log files and deletes aging ones"),
                'parameter'   => __("Number of days to keep archived logs"),
            ],
            default       => []
        };
    }

    /**
     * Call cron without time check
     *
     * @return bool : true if launched
     **/
    public static function callCronForce(): bool
    {
        global $CFG_GLPI;

        if (self::mustRunWebTasks()) {
            $path = htmlescape($CFG_GLPI['root_doc'] . "/front/cron.php");
            echo "<div style=\"background-image: url('$path');\"></div>";
        }

        return true;
    }

    /**
     * Check if any web cron task exist and is enabled
     *
     * @return bool
     **/
    public static function mustRunWebTasks(): bool
    {
        $web_tasks_count = countElementsInTable(self::getTable(), [
            'mode'  => self::MODE_INTERNAL, // "GLPI" mode
            'state' => self::STATE_WAITING,
        ]);

        if ($web_tasks_count > 0) {
            return true;
        }

        $watcher = new self();
        if (!$watcher->getFromDBByCrit(['itemtype' => self::class, 'name' => 'watcher'])) {
            return false;
        }
        if ($watcher->fields['state'] === self::STATE_ERROR) {
            $pending = ['NOT' => ['pending_alert_token' => null]];
            if ($watcher->fields['mode'] !== self::MODE_INTERNAL) {
                $pending['mode'] = self::MODE_INTERNAL;
            }
            return countElementsInTable(self::getTable(), $pending) > 0;
        }
        if ($watcher->fields['state'] === self::STATE_DISABLE) {
            return false;
        }
        return countElementsInTable(self::getTable(), self::getStaleRunCriteria() + ['mode' => self::MODE_INTERNAL]) > 0;
    }

    /**
     * Call cron if time since last launch elapsed
     *
     * @return void
     **/
    public static function callCron(): void
    {
        if (isset($_SESSION["glpicrontimer"])) {
            // call static function callcron() every 5min
            if ((time() - $_SESSION["glpicrontimer"]) > 300) {
                if (self::callCronForce()) {
                    // Restart timer
                    $_SESSION["glpicrontimer"] = time();
                }
            }
        } else {
            // Start timer
            $_SESSION["glpicrontimer"] = time();
        }
    }

    public static function getIcon()
    {
        return "ti ti-settings-automation";
    }

    /**
     * @return void
     * @used-by templates/components/search/controls.html.twig
     */
    public static function showSearchStatusArea(): void
    {
        global $CFG_GLPI;

        $crontask = new self();
        $warnings = [];
        if ($crontask->getNeedToRun(self::MODE_INTERNAL)) {
            $warnings[] = __("You have at least one automatic action configured in GLPI mode, we advise you to switch to CLI mode.");
        }

        if (
            $CFG_GLPI['cron_limit'] < countElementsInTable(
                'glpi_crontasks',
                ['frequency' => MINUTE_TIMESTAMP]
            )
        ) {
            $warnings[] = __("You have more actions scheduled to run every minute than the number allowed to run at once. Increase this config.");
        }

        if (count($warnings) > 0) {
            $msg = __s('Automatic actions may not be running as expected');
            $params = [
                'status_message' => $msg,
                'extra_message' => '<ul>' . implode('', array_map(static fn($warning) => '<li>' . htmlescape($warning) . '</li>', $warnings)) . '</ul>',
            ];
            TemplateRenderer::getInstance()->display(
                'components/search/status_area.html.twig',
                $params
            );
        }
    }

    public function prepareInputForAdd($input)
    {
        unset($input['run_token'], $input['pending_alert_token']);
        return parent::prepareInputForAdd($input);
    }

    public function prepareInputForUpdate($input)
    {
        unset($input['run_token'], $input['pending_alert_token']);
        if (!isset($input['error_count']) && isset($input['state']) && (int) $this->fields['state'] !== self::STATE_WAITING && (int) $input['state'] === self::STATE_WAITING) {
            $input['error_count'] = 0;
        }
        return parent::prepareInputForUpdate($input);
    }
}
