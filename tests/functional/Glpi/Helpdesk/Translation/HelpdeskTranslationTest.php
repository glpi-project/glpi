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

namespace tests\units\Glpi\Form;

use Config;
use Dropdown;
use Entity;
use Glpi\Debug\Profile;
use Glpi\Helpdesk\HelpdeskTranslation;
use Glpi\Helpdesk\Tile\ExternalPageTile;
use Glpi\Helpdesk\Tile\GlpiPageTile;
use Glpi\Helpdesk\Tile\Item_Tile;
use Glpi\Helpdesk\Tile\TilesManager;
use Glpi\Tests\DbTestCase;
use Session;
use Symfony\Component\DomCrawler\Crawler;

class HelpdeskTranslationTest extends DbTestCase
{
    public function testGetLanguagesCanBeAddedToTranslation()
    {
        $this->initHelpdeskWithTranslations();

        $this->assertEquals(
            HelpdeskTranslation::getLanguagesCanBeAddedToTranslation(),
            array_diff_key(
                Dropdown::getLanguages(),
                ['fr_FR' => '', 'es_ES' => '']
            )
        );
    }

    public function testGetTranslationsForHelpdesk(): void
    {
        global $DB;

        $this->initHelpdeskWithTranslations();

        // Orphan translation: entity row removed without the purge cleanup
        $orphan_entity = $this->createItem(Entity::class, [
            'name'        => 'Entity removed without purge',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->createItem(
            HelpdeskTranslation::class,
            [
                'itemtype'     => Entity::class,
                'items_id'     => $orphan_entity->getID(),
                'language'     => 'fr_FR',
                'key'          => Entity::TRANSLATION_KEY_CUSTOM_HELPDESK_HOME_TITLE,
                'translations' => ['one' => 'orphan translation'],
            ],
            ['translations']
        );
        $DB->delete(Entity::getTable(), ['id' => $orphan_entity->getID()]);

        $entity_id = getItemByTypeName(Entity::class, 'Test Root Entity', true);
        $tile_id = array_key_first((new GlpiPageTile())->find(['title' => 'Test Tile']));

        $translations = array_map(
            fn(HelpdeskTranslation $translation): string => sprintf(
                '%s_%d_%s_%s',
                $translation->fields['itemtype'],
                $translation->fields['items_id'],
                $translation->fields['language'],
                $translation->fields['key']
            ),
            HelpdeskTranslation::getTranslationsForHelpdesk()
        );

        $this->assertEqualsCanonicalizing(
            [
                Entity::class . "_{$entity_id}_fr_FR_" . Entity::TRANSLATION_KEY_CUSTOM_HELPDESK_HOME_TITLE,
                Entity::class . "_{$entity_id}_es_ES_" . Entity::TRANSLATION_KEY_CUSTOM_HELPDESK_HOME_TITLE,
                GlpiPageTile::class . "_{$tile_id}_fr_FR_title",
                GlpiPageTile::class . "_{$tile_id}_fr_FR_description",
                GlpiPageTile::class . "_{$tile_id}_es_ES_title",
                GlpiPageTile::class . "_{$tile_id}_es_ES_description",
            ],
            $translations
        );
    }

    public function testListTranslationsHandlersSkipsEntitiesInheritingHelpdeskTitle(): void
    {
        $this->initHelpdeskWithTranslations();

        $custom_entity_id = getItemByTypeName(Entity::class, 'Test Root Entity', true);
        $inheriting_entity = $this->createItem(Entity::class, [
            'name'        => 'Entity inheriting helpdesk title',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertEquals(Entity::CONFIG_PARENT, $inheriting_entity->fields['custom_helpdesk_home_title']);

        $handlers = (new HelpdeskTranslation())->listTranslationsHandlers();

        $this->assertArrayHasKey(sprintf('%s_%d', Entity::getType(), $custom_entity_id), $handlers);
        $this->assertArrayNotHasKey(sprintf('%s_%d', Entity::getType(), $inheriting_entity->getID()), $handlers);
    }

    public function testQueriesCountDoesNotDependOnEntitiesCount(): void
    {
        $this->initHelpdeskWithTranslations();

        $count_queries = function (): int {
            $before = count(Profile::getCurrent()->getDebugInfo()['sql']['queries']);
            HelpdeskTranslation::getTranslationsForHelpdesk();
            (new HelpdeskTranslation())->listTranslationsHandlers();
            return count(Profile::getCurrent()->getDebugInfo()['sql']['queries']) - $before;
        };

        $_SESSION['glpi_use_mode'] = Session::DEBUG_MODE;
        $queries_count = $count_queries();

        $_SESSION['glpi_use_mode'] = Session::NORMAL_MODE;
        for ($i = 0; $i < 10; $i++) {
            $this->createItem(Entity::class, [
                'name'        => "Entity inheriting helpdesk title $i",
                'entities_id' => $this->getTestRootEntity(true),
            ]);
        }
        // Refresh active entities so the new ones are in the restrict criteria
        $this->login();

        $_SESSION['glpi_use_mode'] = Session::DEBUG_MODE;
        $this->assertSame($queries_count, $count_queries());
        $_SESSION['glpi_use_mode'] = Session::NORMAL_MODE;
    }

    public function testGetTranslationForKey()
    {
        $this->initHelpdeskWithTranslations();

        foreach (['fr_FR', 'es_ES'] as $language) {
            foreach ((new HelpdeskTranslation())->listTranslationsHandlers() as $handlers) {
                foreach ($handlers as $handler) {
                    $this->assertEquals(
                        $handler->getKey() . ' in ' . $language,
                        HelpdeskTranslation::getForItemKeyAndLanguage($handler->getItem(), $handler->getKey(), $language)
                            ->getTranslation()
                    );
                }
            }
        }
    }

    public function testTranslate()
    {
        global $CFG_GLPI;

        $this->initHelpdeskWithTranslations();

        $handlers = array_merge(...array_values((new HelpdeskTranslation())->listTranslationsHandlers()));

        // Set the default language
        $_SESSION['glpilanguage'] = $CFG_GLPI['language'];
        foreach ($handlers as $handler) {
            $this->assertEquals(
                HelpdeskTranslation::translate($handler->getItem(), $handler->getKey()),
                $handler->getValue()
            );
        }

        // Set the language to French
        $_SESSION['glpilanguage'] = 'fr_FR';
        foreach ($handlers as $handler) {
            $this->assertEquals(
                $handler->getKey() . ' in ' . Session::getLanguage(),
                HelpdeskTranslation::translate($handler->getItem(), $handler->getKey())
            );
        }

        // Set the language to Spanish
        $_SESSION['glpilanguage'] = 'es_ES';
        foreach ($handlers as $handler) {
            $this->assertEquals(
                $handler->getKey() . ' in ' . Session::getLanguage(),
                HelpdeskTranslation::translate($handler->getItem(), $handler->getKey())
            );
        }

        // Set the language to Portuguese to test the fallback to the default language
        $_SESSION['glpilanguage'] = 'pt_PT';
        foreach ($handlers as $handler) {
            $this->assertEquals(
                $handler->getValue(),
                HelpdeskTranslation::translate($handler->getItem(), $handler->getKey())
            );
        }
    }

    public function testTranslationsCascadeDeleteWhenDeletingTranslatableElements()
    {
        $this->initHelpdeskWithTranslations();

        // Get all translatable handlers before deletion
        $handlers = (new HelpdeskTranslation())->listTranslationsHandlers();
        $translation_items = [];

        // Collect all translated items
        array_walk_recursive(
            $handlers,
            function ($handler) use (&$translation_items): void {
                $translations = HelpdeskTranslation::getTranslationsForItem($handler->getItem());
                if (!empty($translations)) {
                    $item = $handler->getItem();
                    $translation_items[$item->getType() . $item->getID()] = $item;
                }
            }
        );

        // Verify that we have translations before deletion
        $this->assertNotEmpty($translation_items, 'No translations found to test cascade deletion');

        foreach ($translation_items as $item) {
            // Delete the item
            $success = $item->delete(['id' => $item->getID()], true); // Force purge
            $this->assertTrue($success, "Failed to delete item with ID " . $item->getID());

            // Verify that all translations have been cascade deleted
            $remaining_translations = HelpdeskTranslation::getTranslationsForItem($item);
            $this->assertEmpty(
                $remaining_translations,
                "Translations were not cascade deleted for {$item->getType()} {$item->getID()}. Found " . count($remaining_translations) . " remaining translations."
            );

            // Also verify by direct database query
            $translation_count = countElementsInTable(
                HelpdeskTranslation::getTable(),
                [
                    HelpdeskTranslation::$itemtype => $item->getType(),
                    HelpdeskTranslation::$items_id => $item->getID(),
                ]
            );
            $this->assertEquals(
                0,
                $translation_count,
                "Database still contains {$translation_count} translations for deleted {$item->getType()} {$item->getID()}"
            );
        }
    }

    public function testEmptyOriginalValuesWithExistingTranslationAreListed(): void
    {
        // Arrange: add an entity with a custom helpdesk title and its translation
        $this->login();
        $entity = $this->createItem(Entity::class, [
            'name'                        => 'Test Entity for Empty Values',
            'entities_id'                 => $this->getTestRootEntity(true),
            'custom_helpdesk_home_title'  => Entity::HELPDESK_TITLE_CUSTOM,
            '_custom_helpdesk_home_title' => '',
        ]);
        $translation = $this->createItem(
            HelpdeskTranslation::class,
            [
                'itemtype'     => Entity::class,
                'items_id'     => $entity->getID(),
                'language'     => 'fr_FR',
                'key'          => Entity::TRANSLATION_KEY_CUSTOM_HELPDESK_HOME_TITLE,
                'translations' => ['one' => 'custom_helpdesk_home_title in fr_FR'],
            ],
            ['translations']
        );

        // Act: get the handlers and display the translation tab content
        $handlers = $entity->listTranslationsHandlers();

        ob_start();
        HelpdeskTranslation::displayTabContentForItem(new Config());
        $content = ob_get_clean();
        $crawler = new Crawler($content);

        // Assert: handlers with non-empty original values are listed in the translation table
        $this->assertHandlersInTranslationTable(
            current($handlers),
            $crawler,
            1,
            'Handlers with non-empty original values should be listed in the translation table'
        );

        // Arrange: update the entity to have an empty custom helpdesk title
        $this->updateItem(
            Entity::class,
            $entity->getID(),
            [
                '_custom_helpdesk_home_title' => '',
            ],
            ['custom_helpdesk_home_title']
        );

        // Act: display the translation tab content again
        ob_start();
        HelpdeskTranslation::displayTabContentForItem(new Config());
        $content = ob_get_clean();
        $crawler = new Crawler($content);

        // Assert: handlers with empty original values but existing translations are still listed in the translation table
        $this->assertHandlersInTranslationTable(
            current($handlers),
            $crawler,
            1,
            'Handlers with empty original values but existing translations should still be listed in the translation table'
        );

        // Arrange: delete the translation
        $this->deleteItem(
            HelpdeskTranslation::class,
            $translation->getID(),
            true
        );

        // Act: display the translation tab content again
        ob_start();
        HelpdeskTranslation::displayTabContentForItem(new Config());
        $content = ob_get_clean();
        $crawler = new Crawler($content);

        // Assert: handlers with empty original values and no existing translations are not listed in the translation table
        $this->assertHandlersInTranslationTable(
            current($handlers),
            $crawler,
            0,
            'Handlers with empty original values and no existing translations should not be listed in the translation table'
        );
    }

    public function testTranslationTableEscapesItemNames(): void
    {
        // Arrange: create an entity and tiles whose names contain HTML
        $this->login();
        $tiles_manager = TilesManager::getInstance();
        array_map(fn($tile) => $tiles_manager->deleteTile($tile), $tiles_manager->getAllTiles());

        $payload = '<img src="x" onerror="alert(1)">';
        $entity = $this->createItem(Entity::class, [
            'name'                        => "Entity $payload",
            'entities_id'                 => $this->getTestRootEntity(true),
            'custom_helpdesk_home_title'  => Entity::HELPDESK_TITLE_CUSTOM,
            '_custom_helpdesk_home_title' => 'Custom Helpdesk Title',
        ]);
        foreach ([GlpiPageTile::class, ExternalPageTile::class] as $rank => $tile_class) {
            $tile = $this->createItem($tile_class, [
                'title'       => "Tile $payload",
                'description' => 'This is a test tile',
                'url'         => 'https://glpi-project.org',
            ], ['url']);
            $this->createItem(Item_Tile::class, [
                'itemtype_item' => Entity::class,
                'items_id_item' => $entity->getID(),
                'itemtype_tile' => $tile_class,
                'items_id_tile' => $tile->getID(),
                'rank'          => $rank,
            ]);
        }
        $this->createItem(
            HelpdeskTranslation::class,
            [
                'itemtype'     => Entity::class,
                'items_id'     => $entity->getID(),
                'language'     => 'fr_FR',
                'key'          => Entity::TRANSLATION_KEY_CUSTOM_HELPDESK_HOME_TITLE,
                'translations' => ['one' => 'custom_helpdesk_home_title in fr_FR'],
            ],
            ['translations']
        );

        // Act: render the translations tab
        ob_start();
        HelpdeskTranslation::displayTabContentForItem(new Config());
        $content = ob_get_clean();
        $crawler = new Crawler($content);

        // Assert: the names are displayed as text, not interpreted as HTML
        $this->assertCount(0, $crawler->filter('img[onerror]'));
        $categories = $crawler
            ->filter('#helpdesk-translation-modal-fr_FR [data-glpi-helpdesk-translations-subtitle-row]')
            ->each(fn(Crawler $node) => $node->text());
        $this->assertContains("Entities: Entity $payload", $categories);
        $this->assertContains("GLPI page: Tile $payload", $categories);
        $this->assertContains("External page: Tile $payload", $categories);
    }

    public function initHelpdeskWithTranslations(): void
    {
        $this->login();

        // Remove existing tiles
        $tilesManager = TilesManager::getInstance();
        array_map(fn($tile) => $tilesManager->deleteTile($tile), $tilesManager->getAllTiles());

        $entity = $this->createItem(Entity::class, [
            'name'         => 'Test Root Entity',
            'entities_id'  => $this->getTestRootEntity(true),
        ]);

        // Use custom helpdesk title
        $this->updateItem(
            Entity::class,
            $entity->getID(),
            [
                'custom_helpdesk_home_title' => Entity::HELPDESK_TITLE_CUSTOM,
                '_custom_helpdesk_home_title' => 'Custom Helpdesk Title',
            ],
            ['custom_helpdesk_home_title']
        );

        // Add tiles
        $glpi_tile = $this->createItem(
            GlpiPageTile::class,
            [
                'title' => 'Test Tile',
                'description' => 'This is a test tile',
            ]
        );

        $this->createItem(
            Item_Tile::class,
            [
                'itemtype_item' => Entity::class,
                'items_id_item' => $entity->getID(),
                'itemtype_tile' => GlpiPageTile::class,
                'items_id_tile' => $glpi_tile->getID(),
            ]
        );

        // Add translations for the custom helpdesk title
        $this->createItem(
            HelpdeskTranslation::class,
            [
                'itemtype'     => Entity::class,
                'items_id'     => $entity->getID(),
                'language'     => 'fr_FR',
                'key'          => Entity::TRANSLATION_KEY_CUSTOM_HELPDESK_HOME_TITLE,
                'translations' => ['one' => 'custom_helpdesk_home_title in fr_FR'],
            ],
            ['translations']
        );
        $this->createItem(
            HelpdeskTranslation::class,
            [
                'itemtype'     => Entity::class,
                'items_id'     => $entity->getID(),
                'language'     => 'es_ES',
                'key'          => Entity::TRANSLATION_KEY_CUSTOM_HELPDESK_HOME_TITLE,
                'translations' => ['one' => 'custom_helpdesk_home_title in es_ES'],
            ],
            ['translations']
        );

        // Add translations for the tile
        $this->createItem(
            HelpdeskTranslation::class,
            [
                'itemtype'     => GlpiPageTile::class,
                'items_id'     => $glpi_tile->getID(),
                'language'     => 'fr_FR',
                'key'          => 'title',
                'translations' => ['one' => 'title in fr_FR'],
            ],
            ['translations']
        );
        $this->createItem(
            HelpdeskTranslation::class,
            [
                'itemtype'     => GlpiPageTile::class,
                'items_id'     => $glpi_tile->getID(),
                'language'     => 'fr_FR',
                'key'          => 'description',
                'translations' => ['one' => 'description in fr_FR'],
            ],
            ['translations']
        );
        $this->createItem(
            HelpdeskTranslation::class,
            [
                'itemtype'     => GlpiPageTile::class,
                'items_id'     => $glpi_tile->getID(),
                'language'     => 'es_ES',
                'key'          => 'title',
                'translations' => ['one' => 'title in es_ES'],
            ],
            ['translations']
        );
        $this->createItem(
            HelpdeskTranslation::class,
            [
                'itemtype'     => GlpiPageTile::class,
                'items_id'     => $glpi_tile->getID(),
                'language'     => 'es_ES',
                'key'          => 'description',
                'translations' => ['one' => 'description in es_ES'],
            ],
            ['translations']
        );
    }

    /**
     * Assert that handlers are listed (or not) in the translation table.
     *
     * @param array $handlers
     * @param Crawler $crawler
     * @param int $expected_count 0 if not listed, 1 if listed
     * @param string $message
     * @return void
     */
    private function assertHandlersInTranslationTable(
        array $handlers,
        Crawler $crawler,
        int $expected_count,
        string $message
    ): void {
        foreach ($handlers as $handler) {
            $row = $crawler->filter('#helpdesk-translation-modal-fr_FR tbody tr')
                ->reduce(function (Crawler $node) use ($handler): bool {
                    return str_contains($node->text(), $handler->getName());
                });
            $this->assertEquals(
                $expected_count,
                $row->count(),
                $message . " (handler: '{$handler->getName()}')"
            );
        }
    }

    public function testTranslationCannotBeMovedToANonUpdatableEntity(): void
    {
        $this->login();

        $entity_a_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $entity_b_id = getItemByTypeName(Entity::class, '_test_child_2', true);

        $translation_id = $this->createItem(
            HelpdeskTranslation::class,
            [
                'itemtype'     => Entity::class,
                'items_id'     => $entity_a_id,
                'language'     => 'fr_FR',
                'key'          => Entity::TRANSLATION_KEY_CUSTOM_HELPDESK_HOME_TITLE,
                'translations' => ['one' => 'Titre A'],
            ],
            ['translations']
        )->getID();

        // Only entity A is visible
        $this->setEntity('_test_child_1', false);

        $input = [
            'id'           => $translation_id,
            'itemtype'     => Entity::class,
            'items_id'     => $entity_b_id,
            'key'          => Entity::TRANSLATION_KEY_CUSTOM_HELPDESK_HOME_TITLE,
            'language'     => 'fr_FR',
            'translations' => ['one' => 'Injected text'],
        ];

        // Rights checks done by the controllers
        $this->assertFalse((new HelpdeskTranslation())->can(-1, CREATE, $input));
        $translation = new HelpdeskTranslation();
        $this->assertTrue($translation->can($translation_id, UPDATE, $input));

        $this->assertFalse($translation->update($input));

        // The translation is still attached to entity A, unchanged
        $translation = HelpdeskTranslation::getById($translation_id);
        $this->assertSame($entity_a_id, $translation->fields['items_id']);
        $this->assertSame('Titre A', $translation->getTranslation());

        // A legitimate update of the translation text still works
        $this->assertTrue($translation->update([
            'id'           => $translation_id,
            'itemtype'     => Entity::class,
            'items_id'     => $entity_a_id,
            'translations' => ['one' => 'Titre A modifié'],
        ]));
        $this->assertSame('Titre A modifié', HelpdeskTranslation::getById($translation_id)->getTranslation());
    }
}
