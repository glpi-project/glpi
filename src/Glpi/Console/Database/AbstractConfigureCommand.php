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

namespace Glpi\Console\Database;

use Config;
use DBConnection;
use DBmysql;
use Glpi\Console\AbstractCommand;
use Glpi\Console\Exception\EarlyExitException;
use Glpi\DBAL\Doctrine\ConnectionFactory;
use Glpi\System\Requirement\DbTimezones;
use mysqli;
use mysqli_driver;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;

use function Safe\ob_get_clean;
use function Safe\ob_start;

abstract class AbstractConfigureCommand extends AbstractCommand
{
    /**
     * Error code returned if DB configuration succeed.
     *
     * @var int
     */
    public const SUCCESS = 0;

    /**
     * Error code returned if DB connection initialization fails.
     *
     * @var int
     */
    public const ERROR_DB_CONNECTION_FAILED = 1;

    /**
     * Error code returned if DB engine is unsupported.
     *
     * @var int
     */
    public const ERROR_DB_ENGINE_UNSUPPORTED = 2;

    /**
     * Error code returned when trying to configure and having a DB config already set.
     *
     * @var int
     */
    public const ERROR_DB_CONFIG_ALREADY_SET = 3;

    /**
     * Error code returned when failing to save database configuration file.
     *
     * @var int
     */
    public const ERROR_DB_CONFIG_FILE_NOT_SAVED = 4;

    protected bool $requires_db_up_to_date = false;

    protected function configure()
    {

        parent::configure();

        $this->setName('database:install');
        $this->setAliases(['db:install']);
        $this->setDescription('Install database schema');

        $this->addOption(
            'db-host',
            'H',
            InputOption::VALUE_OPTIONAL,
            __('Database host'),
            'localhost'
        );

        $this->addOption(
            'db-name',
            'd',
            InputOption::VALUE_REQUIRED,
            __('Database name')
        );

        $this->addOption(
            'db-password',
            'p',
            InputOption::VALUE_OPTIONAL,
            __('Database password'),
        );

        $this->addOption(
            'db-port',
            'P',
            InputOption::VALUE_OPTIONAL,
            __('Database port')
        );

        $this->addOption(
            'db-user',
            'u',
            InputOption::VALUE_REQUIRED,
            __('Database user')
        );

        $this->addOption(
            'reconfigure',
            'r',
            InputOption::VALUE_NONE,
            __('Reconfigure database, override configuration file if it already exists')
        );

        $this->addOption(
            'strict-configuration',
            null,
            InputOption::VALUE_NONE,
            __('Use strict configuration, to enforce warnings triggering on deprecated or discouraged usages')
        );

        $this->addOption(
            'db-ssl',
            null,
            InputOption::VALUE_NONE,
            __('Enable SSL for database connection')
        );

        $this->addOption(
            'db-ssl-ca',
            null,
            InputOption::VALUE_REQUIRED,
            __('Path to the database SSL CA certificate file')
        );

        $this->addOption(
            'db-ssl-cert',
            null,
            InputOption::VALUE_REQUIRED,
            __('Path to the database SSL client certificate file')
        );

        $this->addOption(
            'db-ssl-key',
            null,
            InputOption::VALUE_REQUIRED,
            __('Path to the database SSL client key file')
        );

        $this->addOption(
            'db-ssl-capath',
            null,
            InputOption::VALUE_REQUIRED,
            __('Path to a directory containing trusted SSL CA certificates')
        );

        $this->addOption(
            'db-ssl-cipher',
            null,
            InputOption::VALUE_REQUIRED,
            __('List of allowable ciphers for SSL database connection')
        );
    }

    protected function interact(InputInterface $input, OutputInterface $output)
    {

        $question_helper = new QuestionHelper();

        // Ask for optional connection options
        $optional_options = [
            'db-host' => ['-H', __('Database host:')],
            'db-port' => ['-P', __('Database port (optional):')],
        ];
        foreach ($optional_options as $name => [$short, $label]) {
            if (!$input->hasParameterOption(['--' . $name, $short])) {
                $default = $this->getDefinition()->getOption($name)->getDefault();
                $default = is_string($default) || is_numeric($default) ? $default : null;
                $hint    = $default !== null ? ' [' . $default . ']' : '';
                $value   = $question_helper->ask($input, $output, new Question($label . $hint . ' ', $default));
                $input->setOption($name, $value ?: $default);
            }
        }

        $questions = [
            'db-name'     => new Question(__('Database name:'), ''), // Required
            'db-user'     => new Question(__('Database user:'), ''), // Required
            'db-password' => new Question(__('Database password:'), ''), // Prompt if null (passed without value)
        ];
        $questions['db-password']->setHidden(true); // Make password input hidden

        foreach ($questions as $name => $question) {
            if (null === $input->getOption($name)) {
                $value = $question_helper->ask($input, $output, $question);
                $input->setOption($name, $value);
            }
        }

        // Ask whether to enable SSL if not explicitly provided via CLI
        if (!$input->hasParameterOption('--db-ssl')) {
            $db_ssl = $question_helper->ask(
                $input,
                $output,
                new ConfirmationQuestion(__('Enable SSL for database connection?') . ' [yes/No] ', false)
            );
            $input->setOption('db-ssl', $db_ssl);
        }

        // Ask for SSL details if SSL is enabled
        if ($input->getOption('db-ssl')) {
            $ssl_options = [
                'db-ssl-ca'     => __('Path to SSL CA certificate file (optional):') . ' ',
                'db-ssl-cert'   => __('Path to SSL client certificate file (optional):') . ' ',
                'db-ssl-key'    => __('Path to SSL client key file (optional):') . ' ',
                'db-ssl-capath' => __('Path to directory containing trusted SSL CA certificates (optional):') . ' ',
                'db-ssl-cipher' => __('List of allowable ciphers for SSL connection (optional):') . ' ',
            ];

            foreach ($ssl_options as $name => $label) {
                if (null === $input->getOption($name)) {
                    $value = $question_helper->ask($input, $output, new Question($label, null));
                    $input->setOption($name, $value ?: null);
                }
            }
        }
    }

    protected function initDbConnection()
    {

        return; // Prevent DB connection
    }

    /**
     * Save database configuration file.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @param bool $compute_flags_from_db
     *
     * @throws InvalidArgumentException
     *
     * @return void
     */
    protected function configureDatabase(
        InputInterface $input,
        OutputInterface $output,
        bool $compute_flags_from_db = true
    ) {

        $db_pass     = $input->getOption('db-password');
        $db_host     = $input->getOption('db-host');
        $db_name     = $input->getOption('db-name');
        $db_port     = $input->getOption('db-port');
        $db_user     = $input->getOption('db-user');
        $db_hostport = $db_host . (!empty($db_port) ? ':' . $db_port : '');

        $reconfigure = $input->getOption('reconfigure');
        $strict_configuration = $input->getOption('strict-configuration');

        $db_ssl         = $input->getOption('db-ssl');
        $db_ssl_ca      = $input->getOption('db-ssl-ca');
        $db_ssl_cert    = $input->getOption('db-ssl-cert');
        $db_ssl_key     = $input->getOption('db-ssl-key');
        $db_ssl_capath  = $input->getOption('db-ssl-capath');
        $db_ssl_cipher  = $input->getOption('db-ssl-cipher');

        if (file_exists(GLPI_CONFIG_DIR . '/config_db.php') && !$reconfigure) {
            // Prevent overriding of existing DB
            throw new EarlyExitException(
                '<error>' . __('Database configuration already exists. Use --reconfigure option to override existing configuration.') . '</error>',
                self::ERROR_DB_CONFIG_ALREADY_SET
            );
        }

        $this->validateConfigInput($input);

        $this->askForDbConfigConfirmation(
            $input,
            $output,
            $db_hostport,
            $db_name,
            $db_user,
            $db_ssl,
            $db_ssl_ca,
            $db_ssl_cert,
            $db_ssl_key,
            $db_ssl_capath,
            $db_ssl_cipher
        );

        // Native `mysqli` calls below are checked through their return values.
        $previous_report_mode = (new mysqli_driver())->report_mode;
        mysqli_report(MYSQLI_REPORT_OFF);
        $mysqli = new mysqli();
        // `ssl_set()` alone only enables SSL when at least one of its parameters is set,
        // `MYSQLI_CLIENT_SSL` must be passed to `real_connect()` to enforce it.
        $flags = 0;
        if ($db_ssl) {
            $flags = MYSQLI_CLIENT_SSL;
            $mysqli->ssl_set($db_ssl_key, $db_ssl_cert, $db_ssl_ca, $db_ssl_capath, $db_ssl_cipher);
        }
        if (intval($db_port) > 0) {
            // Network port
            @$mysqli->real_connect($db_host, $db_user, $db_pass, null, $db_port, null, $flags);
        } else {
            // Unix Domain Socket
            @$mysqli->real_connect($db_host, $db_user, $db_pass, null, 0, $db_port, $flags);
        }

        if (0 !== $mysqli->connect_errno) {
            $message = sprintf(
                __('Database connection failed with message "(%s) %s".'),
                $mysqli->connect_errno,
                $mysqli->connect_error
            );
            throw new EarlyExitException(
                '<error>' . $message . '</error>',
                self::ERROR_DB_CONNECTION_FAILED
            );
        }

        $db_exists = @$mysqli->select_db($db_name);

        ob_start();
        $db_version_data = $mysqli->query('SELECT version()')->fetch_array();
        $checkdb = Config::displayCheckDbEngine(false, $db_version_data[0]);
        $message = ob_get_clean();

        // Doctrine DBAL detects errors through `mysqli_sql_exception`, the reporting mode must be restored.
        mysqli_report($previous_report_mode);

        if ($checkdb > 0) {
            throw new EarlyExitException(
                '<error>' . $message . '</error>',
                self::ERROR_DB_ENGINE_UNSUPPORTED
            );
        }

        if (!$db_exists || $strict_configuration || !$compute_flags_from_db) {
            // Force strict configuration
            $use_utf8mb4 = true;
            $allow_datetime = false;
            $allow_signed_keys = false;
        } else {
            // Instanciate DB to be able to compute boolean properties flags.
            $db = new class ($db_hostport, $db_user, $db_pass, $db_name, $db_ssl, $db_ssl_key, $db_ssl_cert, $db_ssl_ca, $db_ssl_capath, $db_ssl_cipher) extends DBmysql {
                /**
                 * @param string|string[] $dbhost
                 * @param string $dbuser
                 * @param string $dbpassword
                 * @param string $dbdefault
                 * @param bool $dbssl
                 * @param string|null $dbsslkey
                 * @param string|null $dbsslcert
                 * @param string|null $dbsslca
                 * @param string|null $dbsslcapath
                 * @param string|null $dbsslcacipher
                 */
                public function __construct(array|string $dbhost, string $dbuser, string $dbpassword, string $dbdefault, bool $dbssl, ?string $dbsslkey, ?string $dbsslcert, ?string $dbsslca, ?string $dbsslcapath, ?string $dbsslcacipher)
                {
                    $this->dbhost     = $dbhost;
                    $this->dbuser     = $dbuser;
                    $this->dbpassword = $dbpassword;
                    $this->dbdefault  = $dbdefault;
                    $this->dbssl      = $dbssl;
                    $this->dbsslkey   = $dbsslkey;
                    $this->dbsslcert  = $dbsslcert;
                    $this->dbsslca    = $dbsslca;
                    $this->dbsslcapath    = $dbsslcapath;
                    $this->dbsslcacipher  = $dbsslcacipher;
                    parent::__construct();
                }
            };
            $config_flags = $db->getComputedConfigBooleanFlags();
            $use_utf8mb4 = $config_flags[DBConnection::PROPERTY_USE_UTF8MB4] ?? false;
            $allow_datetime = $config_flags[DBConnection::PROPERTY_ALLOW_DATETIME] ?? true;
            $allow_signed_keys = $config_flags[DBConnection::PROPERTY_ALLOW_SIGNED_KEYS] ?? true;
        }
        $log_deprecation_warnings = $strict_configuration;

        DBConnection::setConnectionCharset($mysqli, $use_utf8mb4);

        $are_timezones_available = $this->checkTimezonesAvailability($mysqli);
        $use_timezones = !$allow_datetime && $are_timezones_available;

        $db_name = $mysqli->real_escape_string($db_name);

        $output->writeln(
            '<comment>' . __('Saving configuration file...') . '</comment>',
            OutputInterface::VERBOSITY_VERBOSE
        );
        $result = DBConnection::createMainConfig(
            $db_hostport,
            $db_user,
            $db_pass,
            $db_name,
            $use_timezones,
            $log_deprecation_warnings,
            $use_utf8mb4,
            $allow_datetime,
            $allow_signed_keys,
            GLPI_CONFIG_DIR,
            $db_ssl,
            $db_ssl_key,
            $db_ssl_cert,
            $db_ssl_ca,
            $db_ssl_capath,
            $db_ssl_cipher
        );
        if (!$result) {
            $message = sprintf(
                __('Cannot write configuration file "%s".'),
                GLPI_CONFIG_DIR . DIRECTORY_SEPARATOR . 'config_db.php'
            );
            throw new EarlyExitException(
                '<error>' . $message . '</error>',
                self::ERROR_DB_CONFIG_FILE_NOT_SAVED
            );
        }

        // Set $db instance to use new connection properties
        $this->db = new class (
            $db_hostport,
            $db_user,
            $db_pass,
            $db_name,
            $use_timezones,
            $log_deprecation_warnings,
            $use_utf8mb4,
            $allow_datetime,
            $allow_signed_keys,
            $db_ssl,
            $db_ssl_key,
            $db_ssl_cert,
            $db_ssl_ca,
            $db_ssl_capath,
            $db_ssl_cipher
        ) extends DBmysql {
            /**
             * @param string|string[] $dbhost
             * @param string $dbuser
             * @param string $dbpassword
             * @param string $dbdefault
             * @param bool $use_timezones
             * @param bool $log_deprecation_warnings
             * @param bool $use_utf8mb4
             * @param bool $allow_datetime
             * @param bool $allow_signed_keys
             * @param bool $dbssl
             * @param string|null $dbsslkey
             * @param string|null $dbsslcert
             * @param string|null $dbsslca
             * @param string|null $dbsslcapath
             * @param string|null $dbsslcacipher
             */
            public function __construct(
                string|array $dbhost,
                string $dbuser,
                string $dbpassword,
                string $dbdefault,
                bool $use_timezones,
                bool $log_deprecation_warnings,
                bool $use_utf8mb4,
                bool $allow_datetime,
                bool $allow_signed_keys,
                bool $dbssl,
                ?string $dbsslkey,
                ?string $dbsslcert,
                ?string $dbsslca,
                ?string $dbsslcapath,
                ?string $dbsslcacipher
            ) {
                $this->dbhost     = $dbhost;
                $this->dbuser     = $dbuser;
                $this->dbpassword = $dbpassword;
                $this->dbdefault  = $dbdefault;

                $this->use_timezones     = $use_timezones;
                $this->use_utf8mb4       = $use_utf8mb4;
                $this->allow_datetime    = $allow_datetime;
                $this->allow_signed_keys = $allow_signed_keys;

                $this->log_deprecation_warnings = $log_deprecation_warnings;

                $this->dbssl         = $dbssl;
                $this->dbsslkey      = $dbsslkey;
                $this->dbsslcert     = $dbsslcert;
                $this->dbsslca       = $dbsslca;
                $this->dbsslcapath   = $dbsslcapath;
                $this->dbsslcacipher = $dbsslcacipher;

                $this->clearSchemaCache();
            }
        };
    }

    /**
     * Check if DB is already configured.
     *
     * @return bool
     */
    protected function isDbAlreadyConfigured()
    {

        return file_exists(GLPI_CONFIG_DIR . '/config_db.php');
    }

    /**
     * Validate configuration variables from input.
     *
     * @param InputInterface $input
     *
     * @return void
     * @throws InvalidArgumentException
     */
    protected function validateConfigInput(InputInterface $input)
    {

        $db_name = $input->getOption('db-name');
        $db_user = $input->getOption('db-user');
        $db_pass = $input->getOption('db-password');

        if (empty($db_name)) {
            throw new InvalidArgumentException(
                __('Database name defined by --db-name option cannot be empty.')
            );
        }

        if (empty($db_user)) {
            throw new InvalidArgumentException(
                __('Database user defined by --db-user option cannot be empty.')
            );
        }

        if (null === $db_pass) {
            // Will be null if option used without value and without interaction
            throw new InvalidArgumentException(
                __('--db-password option value cannot be null.')
            );
        }
    }

    /**
     * Ask user to confirm DB configuration.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @param string $db_hostport DB host and port
     * @param string $db_name DB name
     * @param string $db_user DB username
     * @param bool $db_ssl Whether SSL is enabled
     * @param string|null $db_ssl_ca Path to SSL CA certificate file
     * @param string|null $db_ssl_cert Path to SSL client certificate file
     * @param string|null $db_ssl_key Path to SSL client key file
     * @param string|null $db_ssl_capath Path to directory containing trusted SSL CA certificates
     * @param string|null $db_ssl_cipher List of allowable ciphers for SSL connection
     *
     * @return void
     */
    protected function askForDbConfigConfirmation(
        InputInterface $input,
        OutputInterface $output,
        $db_hostport,
        $db_name,
        $db_user,
        bool $db_ssl = false,
        ?string $db_ssl_ca = null,
        ?string $db_ssl_cert = null,
        ?string $db_ssl_key = null,
        ?string $db_ssl_capath = null,
        ?string $db_ssl_cipher = null
    ) {

        $informations = new Table($output);
        $informations->addRow([__('Database host'), $db_hostport]);
        $informations->addRow([__('Database name'), $db_name]);
        $informations->addRow([__('Database user'), $db_user]);
        $informations->addRow([__('SSL'), $db_ssl ? __('Enabled') : __('Disabled')]);
        if ($db_ssl) {
            $informations->addRow([__('SSL CA certificate'), $db_ssl_ca ?? __('None')]);
            $informations->addRow([__('SSL client certificate'), $db_ssl_cert ?? __('None')]);
            $informations->addRow([__('SSL client key'), $db_ssl_key ?? __('None')]);
            $informations->addRow([__('SSL CA path'), $db_ssl_capath ?? __('None')]);
            $informations->addRow([__('SSL cipher'), $db_ssl_cipher ?? __('None')]);
        }
        $informations->render();

        $this->askForConfirmation();
    }

    /**
     * Check timezones availability and return availability state.
     *
     * @param mysqli $mysqli
     *
     * @return bool
     */
    private function checkTimezonesAvailability(mysqli $mysqli): bool
    {

        $db = new class ($mysqli) extends DBmysql {
            /**
             * @param mysqli $dbh
             */
            public function __construct($dbh)
            {
                parent::__construct(null, ConnectionFactory::createFromNativeConnection($dbh));
            }
        };
        $timezones_requirement = new DbTimezones($db);

        if (!$timezones_requirement->isValidated()) {
            $message = __('Timezones usage cannot be activated due to following errors:');
            foreach ($timezones_requirement->getValidationMessages() as $validation_message) {
                $message .= "\n - " . $validation_message;
            }
            $this->output->writeln(
                '<comment>' . $message . '</comment>',
                OutputInterface::VERBOSITY_QUIET
            );
            if ($this->input->getOption('no-interaction')) {
                $message = sprintf(
                    __('Fix them and run the "%1$s" command to enable timezones.'),
                    'php bin/console database:enable_timezones'
                );
                $this->output->writeln('<comment>' . $message . '</comment>', OutputInterface::VERBOSITY_QUIET);
            } else {
                $this->askForConfirmation();
            }
        }

        return $timezones_requirement->isValidated();
    }
}
