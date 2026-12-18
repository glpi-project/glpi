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

use Doctrine\DBAL\Connection;
use Glpi\DBAL\Result;
use Safe\Exceptions\FilesystemException;
use SensitiveParameter;

use function Safe\file_get_contents;
use function Safe\preg_match;
use function Safe\unlink;

/**
 *  Database class for Mysql
 **/
class DBConnection extends CommonGLPI
{
    /**
     * "Use timezones" property name.
     * @var string
     */
    public const PROPERTY_USE_TIMEZONES = 'use_timezones';

    /**
     * "Log deprecation warnings" property name.
     * @var string
     */
    public const PROPERTY_LOG_DEPRECATION_WARNINGS = 'log_deprecation_warnings';

    /**
     * "Use UTF8MB4" property name.
     * @var string
     */
    public const PROPERTY_USE_UTF8MB4 = 'use_utf8mb4';

    /**
     * "Allow datetime" property name.
     * @var string
     */
    public const PROPERTY_ALLOW_DATETIME = 'allow_datetime';

    /**
     * "Allow signed integers in primary/foreign keys" property name.
     * @var string
     */
    public const PROPERTY_ALLOW_SIGNED_KEYS = 'allow_signed_keys';

    /**
     * For replica connection.
     */
    public const PROPERTY_REPLICA = 'replica';

    public const DBCONF_FILE = 'config_db.php';
    public const DBREPLICA_FILE = 'config_db_replica.php';

    protected static bool $notable = true;


    public static function getTypeName($nb = 0)
    {
        return _n('SQL replica', 'SQL replicas', $nb);
    }

    private static function createConfigFile(
        string $classname,
        string $filename,
        string $host,
        string $user,
        string $password,
        string $dbname,
        bool $replica = false,
        bool $use_timezones = false,
        bool $log_deprecation_warnings = false,
        bool $use_utf8mb4 = false,
        bool $allow_datetime = true,
        bool $allow_signed_keys = true,
        string $config_dir = GLPI_CONFIG_DIR,
        bool $dbssl = false,
        ?string $dbsslkey = null,
        ?string $dbsslcert = null,
        ?string $dbsslca = null,
        ?string $dbsslcapath = null,
        ?string $dbsslcacipher = null
    ): bool {
        // Explode host into array (multiple values separated by a space char)
        $host = trim($host);
        if (strpos($host, ' ')) {
            $host = explode(' ', $host);
        }

        $properties = [
            'dbhost'     => $host,
            'dbuser'     => $user,
            'dbpassword' => rawurlencode($password),
            'dbdefault'  => $dbname,
        ];
        if ($replica) {
            $properties[self::PROPERTY_REPLICA] = true;
        }
        if ($use_timezones) {
            $properties[self::PROPERTY_USE_TIMEZONES] = true;
        }
        if ($log_deprecation_warnings) {
            $properties[self::PROPERTY_LOG_DEPRECATION_WARNINGS] = true;
        }
        if ($use_utf8mb4) {
            $properties[self::PROPERTY_USE_UTF8MB4] = true;
        }
        if (!$allow_datetime) {
            $properties[self::PROPERTY_ALLOW_DATETIME] = false;
        }
        if (!$allow_signed_keys) {
            $properties[self::PROPERTY_ALLOW_SIGNED_KEYS] = false;
        }
        if ($dbssl) {
            $properties['dbssl'] = true;
            if ($dbsslkey !== null) {
                $properties['dbsslkey'] = $dbsslkey;
            }
            if ($dbsslcert !== null) {
                $properties['dbsslcert'] = $dbsslcert;
            }
            if ($dbsslca !== null) {
                $properties['dbsslca'] = $dbsslca;
            }
            if ($dbsslcapath !== null) {
                $properties['dbsslcapath'] = $dbsslcapath;
            }
            if ($dbsslcacipher !== null) {
                $properties['dbsslcacipher'] = $dbsslcacipher;
            }
        }

        $config_str = '<?php' . "\n" . 'class ' . $classname . ' extends DBmysql {' . "\n";
        foreach ($properties as $name => $value) {
            /**
             * Result will be printed in a file, no risk of XSS.
             *
             * @psalm-taint-escape html
             */
            $exported_value = call_user_func_array('var_export', [$value, true]);

            $config_str .= sprintf('   public $%s = %s;', $name, $exported_value) . "\n";
        }
        $config_str .= '}' . "\n";

        return Toolbox::writeConfig($filename, $config_str, $config_dir);
    }

    /**
     * Create GLPI main configuration file
     *
     * @since 9.1
     *
     * @param string  $host                      The DB host
     * @param string  $user                      The DB user
     * @param string  $password                  The DB password
     * @param string  $dbname                    The name of the DB
     * @param bool $use_timezones             Flag that indicates if timezones usage should be activated
     * @param bool $log_deprecation_warnings  Flag that indicates if DB deprecation warnings should be logged
     * @param bool $use_utf8mb4               Flag that indicates if utf8mb4 charset/collation should be used
     * @param bool $allow_datetime            Flag that indicates if datetime fields usage should be allowed
     * @param bool $allow_signed_keys         Flag that indicates if signed integers in primary/foreign keys usage should be allowed
     * @param string  $config_dir
     *
     * @return bool
     */
    public static function createMainConfig(
        string $host,
        string $user,
        string $password,
        string $dbname,
        bool $use_timezones = false,
        bool $log_deprecation_warnings = false,
        bool $use_utf8mb4 = false,
        bool $allow_datetime = true,
        bool $allow_signed_keys = true,
        string $config_dir = GLPI_CONFIG_DIR,
        bool $dbssl = false,
        ?string $dbsslkey = null,
        ?string $dbsslcert = null,
        ?string $dbsslca = null,
        ?string $dbsslcapath = null,
        ?string $dbsslcacipher = null
    ): bool {
        return self::createConfigFile(
            classname: 'DB',
            filename: self::DBCONF_FILE,
            host: $host,
            user: $user,
            password: $password,
            dbname: $dbname,
            use_timezones: $use_timezones,
            log_deprecation_warnings: $log_deprecation_warnings,
            use_utf8mb4: $use_utf8mb4,
            allow_datetime: $allow_datetime,
            allow_signed_keys: $allow_signed_keys,
            config_dir: $config_dir,
            dbssl: $dbssl,
            dbsslkey: $dbsslkey,
            dbsslcert: $dbsslcert,
            dbsslca: $dbsslca,
            dbsslcapath: $dbsslcapath,
            dbsslcacipher: $dbsslcacipher,
        );
    }


    /**
     * Change a variable value in config(s) file.
     *
     * @param string $name
     * @param string|bool $value
     * @param bool   $update_replica
     * @param string $config_dir
     *
     * @return bool
     *
     * @since 10.0.0
     */
    public static function updateConfigProperty($name, $value, $update_replica = true, string $config_dir = GLPI_CONFIG_DIR): bool
    {
        return self::updateConfigProperties([$name => $value], $update_replica, $config_dir);
    }


    /**
     * Change variables value in config(s) file.
     *
     * @param array  $properties
     * @param bool   $update_replica
     * @param string $config_dir
     *
     * @return bool
     *
     * @since 10.0.0
     */
    public static function updateConfigProperties(array $properties, $update_replica = true, string $config_dir = GLPI_CONFIG_DIR): bool
    {
        $main_config_file = self::DBCONF_FILE;
        $replica_config_file = self::DBREPLICA_FILE;

        if (!file_exists($config_dir . '/' . $main_config_file)) {
            return false;
        }

        $files = [$main_config_file];
        if ($update_replica && file_exists($config_dir . '/' . $replica_config_file)) {
            $files[] = $replica_config_file;
        }

        foreach ($files as $file) {
            try {
                $config_str = file_get_contents($config_dir . '/' . $file);
            } catch (FilesystemException) {
                return false;
            }

            foreach ($properties as $name => $value) {
                if ($name === 'password' && is_string($value)) {
                    $value = rawurlencode($value);
                }

                $pattern = '/(?<line>' . preg_quote('$' . $name, '/') . '\s*=\s*(?<value>[^;]+)\s*;)' . '/';

                $matches = [];
                if (preg_match($pattern, $config_str, $matches)) {
                    // Property declaration is located in config file, we have to update it.
                    $updated_line = str_replace($matches['value'], var_export($value, true), $matches['line']);
                    $config_str = str_replace($matches['line'], $updated_line, $config_str);
                } else {
                    // Property declaration is not located in config file, we have to add it.
                    $ending_bracket_pos = mb_strrpos($config_str, '}');
                    $config_str = mb_substr($config_str, 0, $ending_bracket_pos)
                    . sprintf('   public $%s = %s;', $name, var_export($value, true)) . "\n"
                    . mb_substr($config_str, $ending_bracket_pos);
                }
            }

            if (!Toolbox::writeConfig($file, $config_str, $config_dir)) {
                return false;
            }
        }

        return true;
    }


    /**
     * Create replicated DB configuration file
     *
     * @param string $host                   The DB host
     * @param string $user                   The DB user
     * @param string $password               The DB password
     * @param string $dbname                 The name of the DB
     * @param bool $use_timezones             Flag that indicates if timezones usage should be activated
     * @param bool $log_deprecation_warnings  Flag that indicates if DB deprecation warnings should be logged
     * @param bool $use_utf8mb4               Flag that indicates if utf8mb4 charset/collation should be used
     * @param bool $allow_datetime            Flag that indicates if datetime fields usage should be allowed
     * @param bool $allow_signed_keys         Flag that indicates if signed integers in primary/foreign keys usage should be allowed
     * @param string $config_dir
     *
     * @return bool for success
     **/
    public static function createReplicaConnectionFile(
        string $host,
        string $user,
        string $password,
        string $dbname,
        bool $use_timezones = false,
        bool $log_deprecation_warnings = false,
        bool $use_utf8mb4 = false,
        bool $allow_datetime = true,
        bool $allow_signed_keys = true,
        string $config_dir = GLPI_CONFIG_DIR
    ): bool {
        return self::createConfigFile(
            classname: 'DBReplica',
            filename: self::DBREPLICA_FILE,
            host: $host,
            user: $user,
            password: $password,
            dbname: $dbname,
            replica: true,
            use_timezones: $use_timezones,
            log_deprecation_warnings: $log_deprecation_warnings,
            use_utf8mb4: $use_utf8mb4,
            allow_datetime: $allow_datetime,
            allow_signed_keys: $allow_signed_keys,
            config_dir: $config_dir
        );
    }

    /**
     * Indicates is the DB replica is active or not
     */
    public static function isDBReplicaActive(): bool
    {
        return file_exists(GLPI_CONFIG_DIR . "/" . self::DBREPLICA_FILE);
    }

    /**
     * Read replica DB configuration file
     *
     * @param ?int $choice  Host number (default NULL)
     *
     * @return DBmysql|void object
     **/
    public static function getDBReplicaConf(?int $choice = null)
    {
        if (self::isDBReplicaActive()) {
            include_once(GLPI_CONFIG_DIR . "/" . self::DBREPLICA_FILE);
            return new DBReplica($choice);
        }
    }

    /**
     * Create a default replica DB configuration file
     *
     * @return void
     */
    public static function createDBReplicaConfig(): void
    {
        global $DB;
        self::createReplicaConnectionFile(
            "localhost",
            "glpi",
            "glpi",
            "glpi",
            $DB->use_timezones,
            $DB->log_deprecation_warnings,
            $DB->use_utf8mb4,
            $DB->allow_datetime,
            $DB->allow_signed_keys
        );
    }

    /**
     * Save changes to the replica DB configuration file
     */
    public static function saveDBReplicaConf(string $host, string $user, string $password, string $DBname): void
    {
        global $DB;
        self::createReplicaConnectionFile(
            $host,
            $user,
            $password,
            $DBname,
            $DB->use_timezones,
            $DB->log_deprecation_warnings,
            $DB->use_utf8mb4,
            $DB->allow_datetime,
            $DB->allow_signed_keys
        );
    }

    /**
     * Delete replica DB configuration file
     *
     * @return void
     */
    public static function deleteDBReplicaConfig(): void
    {
        unlink(GLPI_CONFIG_DIR . "/" . self::DBREPLICA_FILE);
    }


    /**
     * Switch database connection to replica
     *
     * @param ?Connection $connection Replica connection provided by the services container, if available
     *
     * @return bool
     */
    public static function switchToReplica(?Connection $connection = null): bool
    {
        global $DB;

        if (self::isDBReplicaActive()) {
            include_once(GLPI_CONFIG_DIR . "/" . self::DBREPLICA_FILE);
            $DB = new DBReplica(null, $connection);
            return $DB->connected;
        }
        return false;
    }

    /**
     * Switch database connection to replica
     *
     * @return bool
     * @deprecated 12
     */
    public static function switchToSlave()
    {
        Toolbox::deprecated('Use switchToReplica()');
        return self::switchToReplica();
    }

    /**
     * Switch database connection to main
     *
     * @param ?Connection $connection Main connection provided by the services container, if available
     */
    public static function switchToMain(?Connection $connection = null): bool
    {
        global $DB;

        $DB = new DB(null, $connection);
        return $DB->connected;
    }

    /**
     * @return bool
     * @deprecated 12
     */
    public static function switchToMaster()
    {
        Toolbox::deprecated('Use switchToMain()');
        return self::switchToMain();
    }


    /**
     * Get Connection to replica, if exists,
     * and if configured to be used for read only request
     *
     * @return DBmysql object
     **/
    public static function getReadConnection()
    {
        global $CFG_GLPI, $DB;

        if (
            $CFG_GLPI['use_replica_for_search']
            && !$DB->isReplica()
            && self::isDBReplicaActive()
        ) {
            include_once(GLPI_CONFIG_DIR . "/" . self::DBREPLICA_FILE);
            $DBread = new DBReplica();

            if ($DBread->connected) {
                $sql = [
                    'SELECT' => ['MAX' => 'id AS maxid'],
                    'FROM'   => Log::getTable(),
                ];

                switch ($CFG_GLPI['use_replica_for_search']) {
                    case 3: // If synced or read-only account
                        if (Session::isReadOnlyAccount()) {
                            return $DBread;
                        }
                        // no break
                    case 1: // If synced (all changes)
                        $replica  = $DBread->request($sql)->current();
                        $master = $DB->request($sql)->current();
                        if (
                            isset($replica['maxid']) && isset($master['maxid'])
                            && ($replica['maxid'] == $master['maxid'])
                        ) {
                            // Latest Master change available on replica
                            return $DBread;
                        }
                        break;

                    case 2: // If synced (current user changes or profile in read only)
                        if (!isset($_SESSION['glpi_maxhistory'])) {
                            // No change yet
                            return $DBread;
                        }
                        $replica  = $DBread->request($sql)->current();
                        if (
                            isset($replica['maxid'])
                            && ($replica['maxid'] >= $_SESSION['glpi_maxhistory'])
                        ) {
                            // Latest current user change available on replica
                            return $DBread;
                        }
                        break;

                    default: // Always
                        return $DBread;
                }
            }
        }
        return $DB;
    }


    /**
     *  Establish a connection to a mysql server (main or replica)
     *
     * @param bool $use_replica try to connect to replica server first not to main server
     * @param bool $required  connection to the specified server is required
     *                           (if connection failed, do not try to connect to the other server)
     * @param ?Connection $main_connection    Main connection provided by the services container, if available
     * @param ?Connection $replica_connection Replica connection provided by the services container, if available
     *
     * @return bool
     *
     * @since 11.0.0 The `$display` parameter has been removed.
     */
    public static function establishDBConnection(
        $use_replica,
        $required,
        ?Connection $main_connection = null,
        ?Connection $replica_connection = null
    ) {
        global $DB;

        $DB  = null;
        $res = false;

        // First standard config : no use replica : try to connect to master
        if (!$use_replica) {
            $res = self::switchToMain($main_connection);
        }

        // If not already connected to master due to config or error
        if (!$res) {
            // No DB replica : first connection to master give error
            if (!self::isDBReplicaActive()) {
                // replica wanted but not defined -> use master
                // Ignore $required when no replica configured
                if ($use_replica) {
                    $res = self::switchToMain($main_connection);
                }
            } else { // replica DB configured
                // Try to connect to replica if wanted
                if ($use_replica) {
                    $res = self::switchToReplica($replica_connection);
                }

                // No connection to 'mandatory' server
                if (!$res && !$required) {
                    //Try to establish the connection to the other mysql server
                    if ($use_replica) {
                        $res = self::switchToMain($main_connection);
                    } else {
                        $res = self::switchToReplica($replica_connection);
                    }
                    if ($res) {
                        $DB->first_connection = false; // @phpstan-ignore property.nonObject (DB is a global var, phpstan doesnt see that it is an object here)
                    }
                }
            }
        }

        return $res;
    }


    /**
     * Get delay between replica and main
     *
     * @param int $choice  Host number (default NULL)
     *
     * @return int
     **/
    public static function getReplicateDelay($choice = null)
    {

        include_once(GLPI_CONFIG_DIR . "/" . self::DBREPLICA_FILE);
        return (int) (self::getHistoryMaxDate(new DB())
                    - self::getHistoryMaxDate(new DBReplica($choice)));
    }

    /**
     * Get replication status information
     *
     * @return array
     */
    public static function getReplicationStatus(): array
    {

        $data = [];

        // Get source status
        include_once(GLPI_CONFIG_DIR . "/" . self::DBCONF_FILE);
        $db_main = new DB();
        if ($db_main->connected) {
            $global_vars = $db_main->getGlobalVariables([
                'server_id',
                'read_only',
                'version',
            ]);
            foreach ($global_vars as $var_name => $var_value) {
                $data['source'][strtolower($var_name)] = $var_value;
            }

            try {
                /** @var Result $result */
                $result = $db_main->doQuery($db_main->getBinaryLogStatusQuery());

                if ($result && $db_main->numrows($result)) {
                    $row = $db_main->fetchAssoc($result);
                    foreach (['File', 'Position'] as $var_name) {
                        $data['source'][strtolower($var_name)] = $row[$var_name] ?? null;
                    }
                } else {
                    $data['source']['error'] = $db_main->error();
                }
            } catch (Exception $e) {
                global $PHPLOGGER;
                $PHPLOGGER->error(
                    $e->getMessage(),
                    ['exception' => $e]
                );
                $data['source']['error'] = 'Unable to get binary log status. Check if the binary log is enabled on the database server and the database user has the necessary permissions for your specific database to access it (REPLICATION CLIENT, BINLOG MONITOR, etc).';
            }
        } else {
            $data['source']['error'] = $db_main->error();
        }

        // Get replica status
        include_once(GLPI_CONFIG_DIR . "/" . self::DBREPLICA_FILE);
        $db_replica_config = new DBReplica();

        $hosts = is_array($db_replica_config->dbhost) ? $db_replica_config->dbhost : [$db_replica_config->dbhost];
        foreach ($hosts as $num => $host) {
            $data['replica'][$num]['host'] = $host;
            $db_replica = new DBReplica($num);
            if ($db_replica->connected) {
                $global_vars = $db_replica->getGlobalVariables([
                    'server_id',
                    'read_only',
                    'version',
                ]);
                foreach ($global_vars as $var_name => $var_value) {
                    $data['replica'][$num][strtolower($var_name)] = $var_value;
                }

                try {
                    /** @var Result $result */
                    $result = $db_replica->doQuery($db_replica->getReplicaStatusQuery());
                    if ($result && $db_replica->numrows($result)) {
                        $replica_vars = $db_replica->getReplicaStatusVars();

                        $row = $db_replica->fetchAssoc($result);
                        foreach ($replica_vars as $var_name => $var_key) {
                            $data['replica'][$num][$var_name] = $row[$var_key] ?? null;
                        }
                    } else {
                        $data['replica'][$num]['error'] = $db_replica->error();
                    }
                } catch (Exception $e) {
                    global $PHPLOGGER;
                    $PHPLOGGER->error(
                        $e->getMessage(),
                        ['exception' => $e]
                    );
                    $data['replica'][$num]['error'] = 'Unable to get replica status. Check if the database user has the necessary permissions for your specific database to access it (REPLICATION CLIENT, REPLICA MONITOR, etc).';
                }
            } else {
                $data['replica'][$num]['error'] = $db_replica->error();
            }
        }

        return $data;
    }

    /**
     *  Get history max date of a GLPI DB
     *
     * @param DBmysql $DBconnection DB connection used
     *
     * @return int|mixed|null
     */
    public static function getHistoryMaxDate($DBconnection)
    {

        if ($DBconnection->connected) {
            /** @var Result $result */
            $result = $DBconnection->doQuery("SELECT UNIX_TIMESTAMP(MAX(`date_mod`)) AS max_date FROM `glpi_logs`");
            if ($DBconnection->numrows($result) > 0) {
                return $DBconnection->result($result, 0, "max_date");
            }
        }
        return 0;
    }


    /**
     * @param string $name
     *
     * @return array
     */
    public static function cronInfo($name)
    {

        return ['description' => __('Check the SQL replica'),
            'parameter'   => __('Max delay between main and replica (minutes)'),
        ];
    }


    /**
     * Cron process to check DB replica state
     *
     * @param CronTask $task to log and get param
     *
     * @return int
     */
    public static function cronCheckDBreplicate(CronTask $task)
    {
        global $DB;

        //Launch cron only if:
        // 1 the main database is available
        // 2 the replica database is configured
        if (!$DB->isReplica() && self::isDBReplicaActive()) {
            $DBreplica = self::getDBReplicaConf();
            if (is_array($DBreplica->dbhost)) {
                $hosts = $DBreplica->dbhost;
            } else {
                $hosts = [$DBreplica->dbhost];
            }

            foreach ($hosts as $num => $name) {
                $diff = self::getReplicateDelay($num);

                // Quite strange, but allow simple stat
                $task->addVolume($diff);
                if ($diff > 1000000000) { // very large means replica is disconnect
                    $task->log(sprintf(__s("SQL server: %s can't connect to the database"), $name));
                } else {
                    //TRANS: %1$s is the server name, %2$s is the time
                    $task->log(sprintf(
                        __('SQL server: %1$s, difference between main and replica: %2$s'),
                        $name,
                        Html::timestampToString($diff, true)
                    ));
                }

                if ($diff > ($task->fields['param'] * 60)) {
                    //Raise event if replica is not synchronized
                    $options = ['diff'        => $diff,
                        'name'        => $name,
                        'entities_id' => 0,
                    ]; // entity to avoid warning in getReplyTo
                    NotificationEvent::raiseEvent('desynchronization', new self(), $options);
                }
            }
            return 1;
        }
        return 0;
    }


    /**
     * Display in HTML, delay between master and replica
     * 1 line per replica is multiple
     * @param bool $no_display if true, the function returns the HTML string to display
     * @return ($no_display is true ? string : null)
     **/
    public static function showAllReplicateDelay($no_display = false)
    {
        $DBreplica = self::getDBReplicaConf();
        $hosts = is_array($DBreplica->dbhost) ? $DBreplica->dbhost : [$DBreplica->dbhost];
        $output = '';

        foreach ($hosts as $num => $name) {
            $diff = self::getReplicateDelay($num);
            //TRANS: %s is namez of server Mysql
            $output .= htmlescape(sprintf(__('%1$s: %2$s'), __('SQL server'), $name));
            $output .= " - ";
            if ($diff > 1000000000) {
                $output .= __s("can't connect to the database") . "<br>";
            } elseif ($diff) {
                $output .= htmlescape(
                    sprintf(
                        __('%1$s: %2$s'),
                        __('Difference between main and replica'),
                        Html::timestampToString($diff, true)
                    )
                ) . "<br>";
            } else {
                $output .= htmlescape(sprintf(__('%1$s: %2$s'), __('Difference between main and replica'), __('None'))) . "<br>";
            }
        }
        if ($no_display) {
            return $output;
        }
        echo $output;
        return null;
    }


    /**
     * Get system information
     *
     * @return array
     * @phpstan-return array{label: string, content: string}
     **/
    public function getSystemInformation(): array
    {
        // No need to translate, this part always display in english (for copy/paste to forum)
        $content = '';
        if (self::isDBReplicaActive()) {
            $content .= "Active\n";
            $content .= self::showAllReplicateDelay(true);
        } else {
            $content .= "Not active\n";
        }

        return [
            'label' => 'SQL replicas',
            'content' => $content,
        ];
    }


    /**
     * Enable or disable db replication check cron task
     *
     * @param bool $enable Enable or disable cron task (true by default)
     *
     * @return void
     */
    public static function changeCronTaskStatus($enable = true)
    {

        $cron           = new CronTask();
        $cron->getFromDBbyName('DBConnection', 'CheckDBreplicate');
        $input = [
            'id'    => $cron->fields['id'],
            'state' => ($enable ? 1 : 0),
        ];
        $cron->update($input);
    }


    /**
     * Set charset to use for DB connection handler.
     *
     * @param mysqli $dbh
     * @param bool   $use_utf8mb4
     *
     * @return void
     *
     * @since 10.0.0
     * @deprecated 13.0.0 Use `DBmysql::setConnectionCharset()`.
     */
    public static function setConnectionCharset(mysqli $dbh, bool $use_utf8mb4): void
    {
        Toolbox::deprecated('Use `DBmysql::setConnectionCharset()`.');

        $charset = $use_utf8mb4 ? 'utf8mb4' : 'utf8';

        $dbh->set_charset($charset);

        // The mysqli::set_charset function will make COLLATE to be defined to the default one for used charset.
        // As we are not using the default COLLATE, we have to define it using `SET NAMES` query.
        switch ($charset) {
            case 'utf8':
                // Legacy charset, should be deprecated in next major version.
                $dbh->query("SET NAMES 'utf8' COLLATE 'utf8_unicode_ci';");
                break;
            case 'utf8mb4':
                $dbh->query("SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci';");
                break;
            default:
                throw new Exception(sprintf('Charset "%s" is not supported.', $charset));
        }
    }

    /**
     * Return default charset to use.
     *
     * @return string
     *
     * @since 10.0.0
     */
    public static function getDefaultCharset(): string
    {
        global $DB;

        if (self::isDbAvailable() && !$DB->use_utf8mb4) {
            return 'utf8';
        }

        return 'utf8mb4';
    }

    /**
     * Return default collation to use.
     *
     * @return string
     *
     * @since 10.0.0
     */
    public static function getDefaultCollation(): string
    {
        global $DB;

        if (self::isDbAvailable() && !$DB->use_utf8mb4) {
            return 'utf8_unicode_ci';
        }

        return 'utf8mb4_unicode_ci';
    }

    /**
     * Return default sign option to use for primary (and foreign) key fields.
     *
     * @return string
     *
     * @since 10.0.0
     */
    public static function getDefaultPrimaryKeySignOption(): string
    {
        global $DB;

        if (self::isDbAvailable() && $DB->allow_signed_keys) {
            return '';
        }

        return 'unsigned';
    }

    /**
     * Return a DB instance using given connection parameters.
     *
     * @param string $host
     * @param string $user
     * @param string $password
     * @param string $dbname
     *
     * @return DBmysql
     */
    public static function getDbInstanceUsingParameters(string $host, string $user, string $password, string $dbname): DBmysql
    {
        return self::getDbInstanceUsingProperties([
            'dbhost'     => $host,
            'dbuser'     => $user,
            'dbpassword' => rawurlencode($password),
            'dbdefault'  => $dbname,
        ]);
    }

    /**
     * Return a DB instance using given values of the `DBmysql` connection properties.
     *
     * An empty `dbdefault` value connects to the server without selecting any database.
     *
     * @param array<string, mixed> $properties Values indexed by property name (e.g. `dbhost`, `dbuser`, `dbssl`, ...)
     */
    public static function getDbInstanceUsingProperties(
        #[SensitiveParameter]
        array $properties
    ): DBmysql {
        return new class ($properties) extends DBmysql {
            /**
             * @param array<string, mixed> $properties
             */
            public function __construct(
                #[SensitiveParameter]
                array $properties
            ) {
                foreach ($properties as $name => $value) {
                    if (!property_exists(DBmysql::class, $name)) {
                        throw new InvalidArgumentException(sprintf('Unknown "%s" property.', $name));
                    }
                    $this->$name = $value;
                }
                parent::__construct();
            }
        };
    }

    /**
     * Indicates whether the database service is available.
     * @return bool
     */
    public static function isDbAvailable(): bool
    {
        global $DB;

        // @phpstan-ignore instanceof.alwaysTrue ($DB can be null if the DB config file is missing or the service is not yet initialized)
        return $DB instanceof DBmysql && $DB->connected;
    }
}
