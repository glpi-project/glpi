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

namespace tests\units;

use CommonDBTM;
use DefaultFilter;
use Entity;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Search\CriteriaFilter;
use Glpi\Search\FilterableInterface;
use Glpi\Tests\DbTestCase;
use Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Throwable;
use Ticket;
use Webhook;

use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class CriteriaFilterAjaxTest extends DbTestCase
{
    private const INITIAL_CRITERIA = [['link' => 'AND', 'field' => '1', 'searchtype' => 'contains', 'value' => 'initial']];
    private const UPDATED_CRITERIA = [['link' => 'AND', 'field' => '1', 'searchtype' => 'contains', 'value' => 'updated']];

    /**
     * @param array<string, mixed> $post
     */
    private function callCriteriaFilterAjax(array $post): void
    {
        $_POST = $post;
        try {
            include GLPI_ROOT . '/ajax/criteria_filter.php';
        } finally {
            $_POST = [];
        }
    }

    /**
     * @param class-string<CommonDBTM&FilterableInterface> $itemtype
     */
    private function createFilteredItem(string $itemtype): CommonDBTM&FilterableInterface
    {
        $input = ['name' => __FUNCTION__, 'itemtype' => Ticket::class];
        if ($itemtype !== DefaultFilter::class) {
            $input += ['entities_id' => $this->getTestRootEntity(true), 'is_recursive' => 1, 'event' => 'new'];
        }
        $item = $this->createItem($itemtype, $input);
        $this->assertTrue($item->saveFilter(self::INITIAL_CRITERIA));

        return $item;
    }

    /**
     * @return array<string, mixed>
     */
    private function getSaveRequest(CommonDBTM $item): array
    {
        return [
            'action'        => 'save_filter',
            'item_itemtype' => $item::class,
            'item_items_id' => $item->getID(),
            'criteria'      => self::UPDATED_CRITERIA,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getDeleteRequest(CommonDBTM $item): array
    {
        return [
            'action'   => 'delete_filter',
            'itemtype' => $item::class,
            'items_id' => $item->getID(),
        ];
    }

    /**
     * @return iterable<string, array{class-string<CommonDBTM&FilterableInterface>}>
     */
    public static function filterableItemtypeProvider(): iterable
    {
        yield 'notification'   => [Notification::class];
        yield 'webhook'        => [Webhook::class];
        yield 'default filter' => [DefaultFilter::class];
    }

    /**
     * @param class-string<CommonDBTM&FilterableInterface> $itemtype
     */
    #[DataProvider('filterableItemtypeProvider')]
    public function testFilterCannotBeChangedWithoutUpdateRight(string $itemtype): void
    {
        $this->login();
        $item = $this->createFilteredItem($itemtype);

        $this->login('post-only', 'postonly');
        $this->assertFilterChangesAreDenied($item);
    }

    /**
     * @param class-string<CommonDBTM&FilterableInterface> $itemtype
     */
    #[DataProvider('filterableItemtypeProvider')]
    public function testFilterCannotBeChangedWithReadRightOnly(string $itemtype): void
    {
        $this->login();
        $item = $this->createFilteredItem($itemtype);
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = READ;

        $this->assertFilterChangesAreDenied($item);
    }

    public function testFilterCannotBeChangedFromAnotherEntity(): void
    {
        $this->login();
        $notification = $this->createFilteredItem(Notification::class);
        $this->updateItem(Notification::class, $notification->getID(), [
            'entities_id'  => getItemByTypeName(Entity::class, '_test_child_2', true),
            'is_recursive' => 0,
        ]);

        $this->setEntity('_test_child_1', false);
        $this->assertTrue(Notification::canUpdate());
        $this->assertFilterChangesAreDenied($notification);
    }

    private function assertFilterChangesAreDenied(CommonDBTM&FilterableInterface $item): void
    {
        foreach ([$this->getSaveRequest($item), $this->getDeleteRequest($item)] as $request) {
            $denied = false;
            try {
                $this->callCriteriaFilterAjax($request);
            } catch (AccessDeniedHttpException) {
                $denied = true;
            }
            $this->assertTrue($denied, "{$request['action']} should have been denied.");
            $this->assertSame(
                self::INITIAL_CRITERIA,
                CriteriaFilter::getForItem($item)?->fields['search_criteria']
            );
        }
    }

    /**
     * @param class-string<CommonDBTM&FilterableInterface> $itemtype
     */
    #[DataProvider('filterableItemtypeProvider')]
    public function testFilterCanBeChangedWithUpdateRight(string $itemtype): void
    {
        $this->login();
        $item = $this->createFilteredItem($itemtype);
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = READ | UPDATE;

        $this->callCriteriaFilterAjax($this->getSaveRequest($item));
        $this->assertSame(
            self::UPDATED_CRITERIA,
            CriteriaFilter::getForItem($item)?->fields['search_criteria']
        );

        $this->callCriteriaFilterAjax($this->getDeleteRequest($item));
        $this->assertNull(CriteriaFilter::getForItem($item));
    }

    public function testFilterActionsAreOnlyDisplayedWithUpdateRight(): void
    {
        $this->login();
        $notification = $this->createFilteredItem(Notification::class);
        $this->assertCount(2, $this->getVisibleFilterActions($notification));

        $_SESSION['glpiactiveprofile'][Notification::$rightname] = READ;
        $this->assertCount(0, $this->getVisibleFilterActions($notification));
    }

    public function testFilterCreationIsOnlyDisplayedWithUpdateRight(): void
    {
        $this->login();
        $notification = $this->createFilteredItem(Notification::class);
        $this->assertTrue($notification->deleteFilter());
        $this->assertCount(1, $this->renderFilterTab($notification)->filter('#enable_filter_action'));

        $_SESSION['glpiactiveprofile'][Notification::$rightname] = READ;
        $this->assertCount(0, $this->renderFilterTab($notification)->filter('#enable_filter_action'));
    }

    private function getVisibleFilterActions(CommonDBTM&FilterableInterface $item): Crawler
    {
        return $this->renderFilterTab($item)
            ->filter('button[name=save_filters]:not(.d-none), button[name=delete_filters]:not(.d-none)');
    }

    private function renderFilterTab(CommonDBTM&FilterableInterface $item): Crawler
    {
        ob_start();
        try {
            CriteriaFilter::displayTabContentForItem($item);
            return new Crawler(ob_get_clean());
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }
}
