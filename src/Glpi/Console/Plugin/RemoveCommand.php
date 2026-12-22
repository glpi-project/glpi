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

namespace Glpi\Console\Plugin;

use Glpi\Console\AbstractCommand;
use Plugin;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;

/**
 * Does not extend `AbstractPluginCommand`, as an `--all` option is not wanted for an irreversible action.
 */
class RemoveCommand extends AbstractCommand
{
    protected function configure()
    {
        parent::configure();

        $this->setName('plugin:remove');
        $this->setDescription(__('Remove the files of not installed plugin(s)'));

        $this->addArgument(
            'directory',
            InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
            __('Plugin directory')
        );

        $this->addOption(
            'force',
            'f',
            InputOption::VALUE_NONE,
            __('Do not ask for confirmation')
        );
    }

    protected function interact(InputInterface $input, OutputInterface $output)
    {
        if (!empty($input->getArgument('directory'))) {
            return;
        }

        $choices = $this->getRemovablePlugins();
        if ($choices === []) {
            return;
        }

        $question = new ChoiceQuestion(
            __('Which plugin(s) do you want to remove (comma separated values)?'),
            $choices
        );
        $question->setAutocompleterValues(array_keys($choices));
        $question->setMultiselect(true);
        $input->setArgument('directory', (new QuestionHelper())->ask($input, $output, $question));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $plugin = $this->getPluginInstance();

        if ($plugin->isPluginsExecutionSuspended()) {
            $output->writeln(
                '<error>' . __('Plugins execution is suspended. Resume it before removing a plugin.') . '</error>',
                OutputInterface::VERBOSITY_QUIET
            );
            return Command::FAILURE;
        }

        $directories = $input->getArgument('directory');
        if (empty($directories)) {
            $output->writeln(
                '<error>' . __('No plugin to remove.') . '</error>',
                OutputInterface::VERBOSITY_QUIET
            );
            return Command::FAILURE;
        }

        if (!$input->getOption('force')) {
            if (!$input->isInteractive()) {
                $output->writeln(
                    '<error>' . __('The --force option is required in non-interactive mode.') . '</error>',
                    OutputInterface::VERBOSITY_QUIET
                );
                return Command::FAILURE;
            }

            $output->writeln(
                '<error>' . __('This action will permanently delete plugin files.') . '</error>',
                OutputInterface::VERBOSITY_NORMAL
            );
            $this->askForConfirmation(false);
        }

        $failed = false;

        foreach ($directories as $directory) {
            $output->writeln(
                '<info>' . sprintf(__('Processing plugin "%s"...'), $directory) . '</info>',
                OutputInterface::VERBOSITY_NORMAL
            );

            $plugin = $this->getPluginInstance();
            $plugin->checkPluginState($directory, true); // Be sure that plugin information are up to date in DB

            $blockers = $plugin->getRemovalBlockers($directory, true);
            if ($blockers !== []) {
                foreach ($blockers as $blocker) {
                    $output->writeln(
                        '<error>' . sprintf(__('Plugin "%1$s" cannot be removed: %2$s'), $directory, $blocker) . '</error>',
                        OutputInterface::VERBOSITY_QUIET
                    );
                }
                $failed = true;
                continue;
            }

            $other_copies = $plugin->getOtherCopies($directory);

            if (!$plugin->getFromDBbyDir($directory) || !$plugin->remove($plugin->getID())) {
                $output->writeln(
                    '<error>' . sprintf(__('Plugin "%s" removal failed.'), $directory) . '</error>',
                    OutputInterface::VERBOSITY_QUIET
                );
                $this->outputSessionBufferedMessages([WARNING, ERROR]);
                $failed = true;
                continue;
            }

            $this->outputSessionBufferedMessages([WARNING]);
            $output->writeln(
                '<info>' . sprintf(__('Plugin "%s" has been removed.'), $directory) . '</info>',
                OutputInterface::VERBOSITY_NORMAL
            );
            foreach ($other_copies as $other_copy) {
                $output->writeln(
                    '<comment>' . sprintf(__('Another copy of this plugin exists in "%s". It will be listed as not installed after this removal.'), $other_copy) . '</comment>',
                    OutputInterface::VERBOSITY_NORMAL
                );
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Returns the `Plugin` instance used to remove plugins.
     */
    protected function getPluginInstance(): Plugin
    {
        return new Plugin();
    }

    /**
     * @return array<string, string> Removable plugins names, indexed by their key
     */
    private function getRemovablePlugins(): array
    {
        $plugin = $this->getPluginInstance();
        $choices = [];
        $iterator = $this->getDb()->request([
            'FROM'  => Plugin::getTable(),
            'WHERE' => ['state' => [Plugin::ANEW, Plugin::NOTINSTALLED, Plugin::REPLACED]],
        ]);
        foreach ($iterator as $data) {
            if ($plugin->canBeRemoved($data['directory'])) {
                $choices[$data['directory']] = $data['name'];
            }
        }
        ksort($choices, SORT_STRING);

        return $choices;
    }
}
