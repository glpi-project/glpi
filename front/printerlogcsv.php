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

require_once(__DIR__ . '/_check_webserver_config.php');

use Glpi\Csv\CsvResponse;
use Glpi\Csv\PrinterLogCsvExport;
use Glpi\Csv\PrinterLogCsvExportComparison;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Safe\DateTime;

Session::checkRight(Printer::$rightname, READ);

if (isset($_GET["id"])) {
    if (!is_array($_GET["id"]) || $_GET["id"] === []) {
        throw new BadRequestHttpException();
    }
    $printers = [];
    foreach ($_GET["id"] as $id) {
        $printer = Printer::getById((int) $id);
        if ($printer === false) {
            throw new NotFoundHttpException();
        }
        $printers[] = $printer;
    }
    $interval = $_GET['interval'] ?? 'P1Y';
    $start = empty($_GET['start']) ? null : new DateTime($_GET['start']);
    $end = empty($_GET['end']) ? new DateTime() : new DateTime($_GET['end']);
    $format = $_GET['format'] ?? 'dynamic';

    if (count($printers) > 1) {
        CsvResponse::output(
            new PrinterLogCsvExportComparison(
                $printers,
                $interval,
                $start,
                $end,
                $format,
                $_GET['statistic'] ?? 'total_pages'
            ),
        );
    } else {
        CsvResponse::output(
            new PrinterLogCsvExport(
                $printers[0],
                $interval,
                $start,
                $end,
                $format
            ),
        );
    }
}
