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
 * @copyright 2025 Kyndryl Inc.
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

use DBConnection;
use DBmysql;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Schema\Name\OptionallyQualifiedName;
use Glpi\Cache\CacheManager;
use Glpi\Console\Command\ConfigurationCommandInterface;
use Glpi\Console\Exception\EarlyExitException;
use Glpi\Console\Traits\TelemetryActivationTrait;
use Glpi\Progress\ConsoleProgressIndicator;
use Glpi\System\Requirement\DbConfiguration;
use GLPIKey;
use LogicException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Throwable;
use Toolbox;

class InstallCommand extends AbstractConfigureCommand implements ConfigurationCommandInterface
{
    use TelemetryActivationTrait;

    /**
     * MySQL error code returned when connecting to an unknown database.
     */
    private const ER_BAD_DB_ERROR = 1049;

    /**
     * Error code returned when failing to create database.
     *
     * @var int
     */
    public const ERROR_DB_CREATION_FAILED = 5;

    /**
     * Error code returned when trying to install and having a DB already containing glpi_* tables.
     *
     * @var int
     */
    public const ERROR_DB_ALREADY_CONTAINS_TABLES = 6;

    /**
     * Error code returned when failing to create database schema.
     *
     * @var int
     */
    public const ERROR_SCHEMA_CREATION_FAILED = 7;

    /**
     * Error code returned when failing to create encryption key file.
     *
     * @var int
     */
    public const ERROR_CANNOT_CREATE_ENCRYPTION_KEY_FILE = 8;

    /**
     * Error code returned if DB configuration is not compatible with large indexes.
     *
     * @var int
     */
    public const ERROR_INCOMPATIBLE_DB_CONFIG = 9;

    protected function configure()
    {

        parent::configure();

        $this->setName('database:install');
        $this->setAliases(['db:install']);
        $this->setDescription('Install database schema');

        $this->addOption(
            'default-language',
            'L',
            InputOption::VALUE_OPTIONAL,
            __('Default language of GLPI'),
            'en_GB'
        );

        $this->addOption(
            'force',
            'f',
            InputOption::VALUE_NONE,
            __('Force execution of installation, overriding existing database')
        );

        $this->registerTelemetryActivationOptions($this->getDefinition());
    }

    protected function initialize(InputInterface $input, OutputInterface $output)
    {
        parent::initialize($input, $output);

        $this->outputWarningOnMissingOptionnalRequirements();
    }

    protected function interact(InputInterface $input, OutputInterface $output)
    {

        if (
            $this->isDbAlreadyConfigured()
            && $this->isInputContainingConfigValues($input, $output)
            && !$input->getOption('reconfigure')
        ) {
            $question_helper = new QuestionHelper();
            $reconfigure = $question_helper->ask(
                $input,
                $output,
                new ConfirmationQuestion(
                    __('Command input contains configuration options that may override existing configuration.')
                    . PHP_EOL
                    . __('Do you want to reconfigure database?') . ' [Yes/no]',
                    true
                )
            );
            $input->setOption('reconfigure', $reconfigure);
        }

        if (!$this->isDbAlreadyConfigured() || $input->getOption('reconfigure')) {
            parent::interact($input, $output);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$output instanceof ConsoleOutputInterface) {
            throw new LogicException('This command accepts only an instance of "ConsoleOutputInterface".');
        }

        $default_language = $input->getOption('default-language');
        $force            = $input->getOption('force');

        if (
            $this->isDbAlreadyConfigured()
            && $this->isInputContainingConfigValues($input, $output)
            && !$input->getOption('reconfigure')
        ) {
            // Prevent overriding of existing DB when input contains configuration values and
            // --reconfigure option is not used.
            $output->writeln(
                '<error>' . __('Database configuration already exists. Use --reconfigure option to override existing configuration.') . '</error>'
            );
            return self::ERROR_DB_CONFIG_ALREADY_SET;
        }

        if (!$this->isDbAlreadyConfigured() || $input->getOption('reconfigure')) {
            $this->configureDatabase($input, $output, false);

            // Ensure global $DB is updated (used by GLPIKey)
            global $DB;
            $DB = $this->db;

            $db_host     = $input->getOption('db-host');
            $db_port     = $input->getOption('db-port');
            $db_hostport = $db_host . (!empty($db_port) ? ':' . $db_port : '');
            $db_name     = $input->getOption('db-name');
            $db_user     = $input->getOption('db-user');
            $db_pass     = $input->getOption('db-password');
        } else {
            // Ask to confirm installation based on existing configuration.
            global $DB;

            // $DB->dbhost can be array when using round robin feature
            $db_hostport = is_array($DB->dbhost) ? $DB->dbhost[0] : $DB->dbhost;

            $hostport = explode(':', $db_hostport);
            $db_host = $hostport[0];
            if (count($hostport) < 2) {
                // Host only case
                $db_port = null;
            } else {
                // Host:port case or :Socket case
                $db_port = $hostport[1];
            }

            $db_name = $DB->dbdefault;
            $db_user = $DB->dbuser;
            $db_pass = rawurldecode($DB->dbpassword); //rawurldecode as in DBmysql::connect()

            $this->askForDbConfigConfirmation(
                $input,
                $output,
                $db_hostport,
                $db_name,
                $db_user
            );

            $this->db = $DB;
        }

        // Create security key
        $glpikey = new GLPIKey();
        if (!$glpikey->keyExists() && !$glpikey->generate(update_db: false)) {
            $message = __('Security key cannot be generated!');
            $output->writeln('<error>' . $message . '</error>', OutputInterface::VERBOSITY_QUIET);
            return self::ERROR_CANNOT_CREATE_ENCRYPTION_KEY_FILE;
        }

        // Connect to the server, without selecting the database, as it may not exist yet.
        $db_properties = [
            'dbhost'        => $db_hostport,
            'dbuser'        => $db_user,
            'dbpassword'    => rawurlencode($db_pass),
            'use_utf8mb4'   => true,
            'dbssl'         => $this->getDb()->dbssl,
            'dbsslkey'      => $this->getDb()->dbsslkey,
            'dbsslcert'     => $this->getDb()->dbsslcert,
            'dbsslca'       => $this->getDb()->dbsslca,
            'dbsslcapath'   => $this->getDb()->dbsslcapath,
            'dbsslcacipher' => $this->getDb()->dbsslcacipher,
        ];
        $server_db = DBConnection::getDbInstanceUsingProperties(['dbdefault' => ''] + $db_properties);
        if (!$server_db->connected) {
            $message = sprintf(
                __('Database connection failed with message "(%s) %s".'),
                $server_db->errno(),
                $server_db->error()
            );
            $output->writeln('<error>' . $message . '</error>', OutputInterface::VERBOSITY_QUIET);
            return self::ERROR_DB_CONNECTION_FAILED;
        }

        // Check for compatibility with utf8mb4 usage.
        $config_requirement = new DbConfiguration($server_db);
        if (!$config_requirement->isValidated()) {
            $msg = '<error>' . __('Database configuration is not compatible with "utf8mb4" usage.') . '</error>';
            foreach ($config_requirement->getValidationMessages() as $validation_message) {
                $msg .= "\n" . '<error> - ' . $validation_message . '</error>';
            }
            throw new EarlyExitException($msg, self::ERROR_INCOMPATIBLE_DB_CONFIG);
        }

        // Create database or select existing one
        $output->writeln(
            '<comment>' . __('Creating the database...') . '</comment>',
            OutputInterface::VERBOSITY_VERBOSE
        );
        $db = DBConnection::getDbInstanceUsingProperties(['dbdefault' => $db_name] + $db_properties);
        if (!$db->connected && $db->errno() === self::ER_BAD_DB_ERROR) {
            try {
                $server_db->getConnection()->createSchemaManager()->createDatabase($server_db->getConnection()->quoteSingleIdentifier($db_name));
            } catch (DBALException $e) {
                [$error, $errno] = DBmysql::getDriverError($e);
                $message = sprintf(
                    __('Database creation failed with message "(%s) %s".'),
                    $errno,
                    $error
                );
                $output->writeln('<error>' . $message . '</error>', OutputInterface::VERBOSITY_QUIET);
                return self::ERROR_DB_CREATION_FAILED;
            }
            $db = DBConnection::getDbInstanceUsingProperties(['dbdefault' => $db_name] + $db_properties);
        }
        $server_db->close();
        if (!$db->connected) {
            $message = sprintf(
                __('Database creation failed with message "(%s) %s".'),
                $db->errno(),
                $db->error()
            );
            $output->writeln('<error>' . $message . '</error>', OutputInterface::VERBOSITY_QUIET);
            return self::ERROR_DB_CREATION_FAILED;
        }

        // Prevent overriding of existing DB
        $glpi_tables = array_filter(
            $db->getConnection()->createSchemaManager()->introspectTableNames(),
            static fn(OptionallyQualifiedName $name): bool => str_starts_with(strtolower($name->getUnqualifiedName()->getValue()), 'glpi_')
        );
        $db->close();
        if ($glpi_tables !== [] && !$force) {
            $output->writeln(
                '<error>' . __('Database already contains "glpi_*" tables. Use --force option to override existing database.') . '</error>'
            );
            return self::ERROR_DB_ALREADY_CONTAINS_TABLES;
        }

        $output->writeln(
            '<comment>' . __('Initializing database tables and default data...') . '</comment>',
            OutputInterface::VERBOSITY_VERBOSE
        );

        $progress_indicator = new ConsoleProgressIndicator($output);
        try {
            $this->getDb()->connect(); // Reconnect DB to ensure it uses update configuration (see `self::configureDatabase()`)

            Toolbox::createSchema($default_language, $this->db, $progress_indicator);
        } catch (Throwable $e) {
            $progress_indicator->fail();

            $message = sprintf(
                __('An error occurred during the database initialization. The error was: %s'),
                $e->getMessage()
            );
            $output->writeln('<error>' . $message . '</error>', OutputInterface::VERBOSITY_QUIET);
            return self::ERROR_SCHEMA_CREATION_FAILED;
        }

        (new CacheManager())->resetAllCaches(); // Ensure cache will not use obsolete data

        $this->handTelemetryActivation($input, $output);

        return 0; // Success
    }

    public function getConfigurationFilesToUpdate(InputInterface $input): array
    {
        $config_files_to_update = [
            'glpicrypt.key', // key is regenerated everytime
        ];
        if (!$this->isDbAlreadyConfigured() || $input->hasParameterOption('--reconfigure', true)) {
            $config_files_to_update[] = 'config_db.php';
        }
        return $config_files_to_update;
    }

    /**
     * Check if input contains DB config options.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     *
     * @return bool
     */
    private function isInputContainingConfigValues(InputInterface $input, OutputInterface $output)
    {

        $config_options = [
            'db-host',
            'db-port',
            'db-name',
            'db-user',
            'db-password',
            'db-ssl',
            'db-ssl-ca',
            'db-ssl-cert',
            'db-ssl-key',
            'db-ssl-capath',
            'db-ssl-cipher',
        ];
        foreach ($config_options as $option) {
            $default_value = $this->getDefinition()->getOption($option)->getDefault();
            $input_value   = $input->getOption($option);

            if ($default_value !== $input_value) {
                return true;
            }
        }

        return false;
    }
}
