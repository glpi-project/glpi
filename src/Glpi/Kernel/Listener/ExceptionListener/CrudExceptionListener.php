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

namespace Glpi\Kernel\Listener\ExceptionListener;

use Glpi\Error\ErrorHandler;
use Glpi\Exception\Crud\CrudException;
use Glpi\Exception\Crud\ValidationException;
use Glpi\Exception\Http\HttpException;
use Glpi\Http\RedirectResponse;
use Html;
use Session;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turns the CRUD exceptions that have not been caught by the controller into a response that
 * makes sense for the end user, instead of a generic error page.
 */
final readonly class CrudExceptionListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            // priority = 1 to be executed before the default Symfony listeners
            KernelEvents::EXCEPTION => ['onKernelException', 1],
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            // Ignore sub-requests.
            return;
        }

        $throwable = $event->getThrowable();
        if (!$throwable instanceof CrudException) {
            return;
        }

        $request = $event->getRequest();

        if ($request->isXmlHttpRequest() || $request->getPreferredFormat() !== 'html') {
            // Let the error controller render the error in the expected format, with a message that
            // can be displayed to the end user. The technical failure is logged by the default listeners.
            $http_exception = new HttpException(
                $throwable instanceof ValidationException
                    ? Response::HTTP_UNPROCESSABLE_ENTITY
                    : Response::HTTP_INTERNAL_SERVER_ERROR,
                $throwable->getMessage(),
                $throwable
            );
            $http_exception->setMessageToDisplay($throwable->getUserMessage());
            $event->setThrowable($http_exception);
            return;
        }

        if (!$throwable instanceof ValidationException) {
            // Setting a response stops the event propagation, the default listeners will not log it.
            ErrorHandler::logCaughtException($throwable);
        }

        Session::addMessageAfterRedirect(htmlescape($throwable->getUserMessage()), false, ERROR);
        $event->setResponse(new RedirectResponse(Html::getBackUrl() ?: $request->getBasePath() . '/'));
    }
}
