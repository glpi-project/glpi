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

namespace Glpi\Controller\UnreadItem;

use Glpi\Application\View\TemplateRenderer;
use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\HttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use UnreadItem;

use function Safe\session_write_close;

final class BellController extends AbstractController
{
    #[Route("/UnreadItem/Bell/Count", name: "glpi_unread_item_bell_count", methods: "GET")]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function count(): JsonResponse
    {
        $this->releaseSession();

        return new JsonResponse(['count' => UnreadItem::countUnread()]);
    }

    #[Route("/UnreadItem/Bell/Entries", name: "glpi_unread_item_bell_entries", methods: "GET")]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function entries(Request $request): JsonResponse
    {
        $this->releaseSession();

        // no "?before=" on the first page: getInt() then gives 0
        $before_id = $request->query->getInt('before') ?: null;
        $page = UnreadItem::getBellPage($before_id);

        return new JsonResponse([
            'html'     => TemplateRenderer::getInstance()->render(
                'components/unread_items/bell_entries.html.twig',
                ['entries' => UnreadItem::getBellEntries($page['rows'])]
            ),
            'has_more' => $page['has_more'],
            'last_id'  => $page['last_id'],
            'count'    => UnreadItem::countUnread(),
        ]);
    }

    #[Route(
        "/UnreadItem/{id}/Read",
        name: "glpi_unread_item_read",
        requirements: ['id' => '\d+'],
        methods: "POST",
    )]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function read(int $id): JsonResponse
    {
        $this->releaseSession();
        $this->checkWritable();

        if (UnreadItem::getVisibleIds([$id]) === []) {
            throw new AccessDeniedHttpException();
        }
        UnreadItem::markAsRead([$id]);

        return new JsonResponse([
            'count'  => UnreadItem::countUnread(),
            'parent' => UnreadItem::getParentWithoutUnread($id),
        ]);
    }

    #[Route(
        "/UnreadItem/{id}/Unread",
        name: "glpi_unread_item_unread",
        requirements: ['id' => '\d+'],
        methods: "POST",
    )]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function unread(int $id): JsonResponse
    {
        $this->releaseSession();
        $this->checkWritable();

        if (UnreadItem::getVisibleIds([$id]) === []) {
            throw new AccessDeniedHttpException();
        }
        UnreadItem::markAsUnread([$id]);

        return new JsonResponse(['count' => UnreadItem::countUnread()]);
    }

    #[Route("/UnreadItem/ReadAll", name: "glpi_unread_item_read_all", methods: "POST")]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function readAll(): JsonResponse
    {
        $this->releaseSession();
        $this->checkWritable();

        UnreadItem::markAllAsRead();

        return new JsonResponse(['count' => UnreadItem::countUnread()]);
    }

    /**
     * Nothing is written in the session: do not block the other requests of the user,
     * the bell calls the server every minute
     */
    private function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    /**
     * On a read-only replica nothing is written: do not report a success,
     * the browser tabs would display items as read while they are not
     */
    private function checkWritable(): void
    {
        global $DB;

        if ($DB->isReplica()) {
            throw new HttpException(503, 'The database is read-only.');
        }
    }
}
