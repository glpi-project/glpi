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

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Exception\Http\HttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Inventory\Conf;
use Glpi\Toolbox\Filesystem;
use Safe\Exceptions\UrlException;

use function Safe\base64_decode;
use function Safe\session_destroy;
use function Safe\session_id;
use function Safe\sha1_file;

$doc = new Document();

if (isset($_GET['docid'])) {
    // Get file corresponding to given Document id.

    // Allow anonymous access at this point to be able to serve documents related to
    // public FAQ.
    // Document::canViewFile() will do appropriate checks depending on GLPI configuration.

    if (!$doc->getFromDB($_GET['docid'])) {
        $exception = new NotFoundHttpException();
        $exception->setMessageToDisplay(__('Unknown file'));
        throw $exception;
    }

    $file = $doc->fields['filepath'] !== null
        ? Filesystem::getPathIfInsideDirectory($doc->fields['filepath'], GLPI_DOC_DIR)
        : null;

    if ($file === null) {
        $exception = new NotFoundHttpException();
        $exception->setMessageToDisplay(sprintf(__('File %s not found.'), $doc->fields['filename']));
        throw $exception;
    }

    // Try to load the session from the API Token.
    $session_token_header = Toolbox::getHeader('Session-Token');
    try {
        $session_token = $session_token_header !== null
            ? (new GLPIKey())->decrypt(base64_decode($session_token_header))
            : null;
    } catch (UrlException) {
        // malformed session token
        $session_token = null;
    }

    if ($session_token !== null) {
        $current_session = session_id();

        // Clean current session
        if ($current_session !== '' && $current_session !== $session_token) {
            session_destroy();
        }

        // Load API session
        session_id($session_token);
        Session::start();
    }

    if ($doc->canViewFile($_GET)) {
        if (
            $doc->fields['sha1sum']
            && $doc->fields['sha1sum'] != sha1_file($file)
        ) {
            $exception = new HttpException(500);
            $exception->setMessageToDisplay(__('File is altered (bad checksum)'));
            throw $exception;
        } else {
            return $doc->getAsResponse();
        }
    } else {
        $exception = new AccessDeniedHttpException();
        $exception->setMessageToDisplay(__('Unauthorized access to this file'));
        throw $exception;
    }
} elseif (isset($_GET["file"])) {
    // Get file corresponding to given path.

    Session::checkLoginUser(); // Do not allow anonymous access

    $splitter = explode("/", $_GET["file"], 2);
    $mime = null;
    if (count($splitter) == 2) {
        $expires_headers = false;
        $send = false;
        if ($splitter[0] == "_pictures") {
            $file = Filesystem::getPathIfInsideDirectory($splitter[1], GLPI_PICTURE_DIR);

            if ($file !== null && Document::isImage($file)) {
                // Can use expires header as picture file path changes when picture changes.
                $expires_headers = true;
                $send = $file;
            }
        }

        if ($splitter[0] == "_inventory" && Session::haveRight(Conf::$rightname, READ)) {
            $file = Filesystem::getPathIfInsideDirectory($splitter[1], GLPI_INVENTORY_DIR);

            if ($file !== null &&  (new Conf())->isInventoryFile($file)) {
                $send = $file;

                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = ($finfo->file($send));
                switch ($mime) {
                    case 'text/xml':
                        $mime = 'application/xml';
                        break;
                }
            }
        }

        if ($send !== false) {
            return Toolbox::getFileAsResponse($send, $splitter[1], $mime, $expires_headers);
        } else {
            $exception = new AccessDeniedHttpException();
            $exception->setMessageToDisplay(__('Unauthorized access to this file'));
            throw $exception;
        }
    } else {
        $exception = new BadRequestHttpException();
        $exception->setMessageToDisplay(__('Invalid filename'));
        throw $exception;
    }
}
