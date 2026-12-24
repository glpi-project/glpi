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

namespace Glpi\Kernel\Listener\RequestListener;

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\SessionExpiredException;
use Glpi\Form\ApiFormSession;
use Glpi\Http\RequestRouterTrait;
use Glpi\Kernel\ListenersPriority;
use Session;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class ApiFormSessionListener implements EventSubscriberInterface
{
    use RequestRouterTrait;

    /**
     * @param ?string   $glpi_root          GLPI root directory on filesystem
     * @param ?string[] $plugin_directories GLPI plugins root directories on filesystem
     */
    public function __construct(?string $glpi_root = null, ?array $plugin_directories = null)
    {
        $this->glpi_root = $glpi_root ?? GLPI_ROOT;
        $this->plugin_directories = $plugin_directories ?? GLPI_PLUGINS_DIRECTORIES;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', ListenersPriority::REQUEST_LISTENERS_PRIORITIES[self::class]],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !ApiFormSession::isActive()) {
            return;
        }

        $path = $this->normalizePath($event->getRequest());
        if ($path === ApiFormSession::OPENING_PATH) {
            // The code replaces the current session, even if it is no longer valid.
            return;
        }

        try {
            if (ApiFormSession::isExpired() || !ApiFormSession::isClientAllowed()) {
                throw new SessionExpiredException();
            }
            // The form pages are public, they do not check by themselves that the account is still valid.
            Session::checkValidSessionId();
        } catch (SessionExpiredException $e) {
            Session::destroy();
            throw $e;
        }

        if (!ApiFormSession::isPathAllowed($path)) {
            throw new AccessDeniedHttpException();
        }
    }
}
