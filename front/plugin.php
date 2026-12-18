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
use Glpi\Marketplace\View;

require_once(__DIR__ . '/_check_webserver_config.php');

(new Config())->checkGlobal(UPDATE);

// This has to be called before search process is called, in order to add
// "new" plugins in DB to be able to display them.
$plugin = new Plugin();
$plugin->checkStates(true);

Html::header(__('Setup'), '', "config", "plugin");

View::showFeatureSwitchDialog();

echo $plugin->getPluginsUpdatableAlert();
echo $plugin->getPluginsListSuspendBanner();

Search::show('Plugin');

echo TemplateRenderer::getInstance()->renderFromStringTemplate(<<<TWIG
    <div class="text-center my-2">
        <a href="https://plugins.glpi-project.org" class="btn btn-primary" role="button">
            <i class="ti ti-eye" aria-hidden="true"></i>
            <span>{{ label }}</span>
        </a>
    </div>
    <div class="text-center my-2">
        <a href="{{ updates_url }}" class="link-secondary small">
            <i class="ti ti-refresh-alert" aria-hidden="true"></i>
            <span>{{ updates_label }}</span>
        </a>
    </div>
TWIG, [
    'label'         => __('See the catalog of plugins'),
    'updates_url'   => Config::getFormURL() . '?forcetab=' . urlencode('Config$' . Config::GLPI_UPDATES_TAB),
    'updates_label' => __('Check the plugins availability for the next GLPI versions'),
]);

Html::footer();
