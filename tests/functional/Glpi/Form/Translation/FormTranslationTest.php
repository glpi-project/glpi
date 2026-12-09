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

namespace tests\units\Glpi\Form;

use Dropdown;
use Glpi\Controller\Form\Translation\GetFormTranslationController;
use Glpi\Form\Form;
use Glpi\Form\FormTranslation;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionTypeSelectable;
use Glpi\Form\QuestionType\QuestionTypeDropdown;
use Glpi\Form\QuestionType\QuestionTypeDropdownExtraDataConfig;
use Glpi\Form\QuestionType\QuestionTypeSelectableExtraDataConfig;
use Glpi\Form\QuestionType\QuestionTypeShortText;
use Glpi\Form\QuestionType\QuestionTypesManager;
use Glpi\Form\QuestionType\TranslationAwareQuestionType;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Session;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

use function Safe\json_encode;

class FormTranslationTest extends DbTestCase
{
    use FormTesterTrait;

    public function testGetLanguagesCanBeAddedToTranslation()
    {
        $form = $this->createFormWithTranslations();

        $this->assertEquals(
            FormTranslation::getLanguagesCanBeAddedToTranslation($form->getID()),
            array_diff_key(
                Dropdown::getLanguages(),
                ['fr_FR' => '', 'es_ES' => '']
            )
        );
    }

    public function testGetTranslationForKey()
    {
        $form = $this->createFormWithTranslations();

        foreach (['fr_FR', 'es_ES'] as $language) {
            foreach ($form->listTranslationsHandlers() as $handlers) {
                foreach ($handlers as $handler) {
                    $this->assertEquals(
                        $handler->getKey() . ' in ' . $language,
                        FormTranslation::getForItemKeyAndLanguage($handler->getItem(), $handler->getKey(), $language)
                            ->getTranslation()
                    );
                }
            }
        }
    }

    public function testTranslate()
    {
        global $CFG_GLPI;

        $form = $this->createFormWithTranslations();
        $handlers = array_merge(...array_values($form->listTranslationsHandlers()));

        $this->login();

        // Set the default language
        $_SESSION['glpilanguage'] = $CFG_GLPI['language'];
        foreach ($handlers as $handler) {
            $this->assertEquals(
                FormTranslation::translate($handler->getItem(), $handler->getKey()),
                $handler->getValue()
            );
        }

        // Set the language to French
        $_SESSION['glpilanguage'] = 'fr_FR';
        foreach ($handlers as $handler) {
            $this->assertEquals(
                FormTranslation::translate($handler->getItem(), $handler->getKey()),
                $handler->getKey() . ' in ' . Session::getLanguage()
            );
        }

        // Set the language to Spanish
        $_SESSION['glpilanguage'] = 'es_ES';
        foreach ($handlers as $handler) {
            $this->assertEquals(
                FormTranslation::translate($handler->getItem(), $handler->getKey()),
                $handler->getKey() . ' in ' . Session::getLanguage()
            );
        }

        // Set the language to Portuguese to test the fallback to the default language
        $_SESSION['glpilanguage'] = 'pt_PT';
        foreach ($handlers as $handler) {
            $this->assertEquals(
                FormTranslation::translate($handler->getItem(), $handler->getKey()),
                $handler->getValue()
            );
        }
    }

    public function testListTranslationHandlersFromFormWithHorizontalLayout(): void
    {
        $form_builder = (new FormBuilder())
            ->addQuestion(
                name: 'First question in first section',
                type: QuestionTypeShortText::class,
                horizontal_rank: 0,
            )
            ->addQuestion(
                name: 'Second question in first section',
                type: QuestionTypeShortText::class,
                horizontal_rank: 1,
            )
            ->addQuestion(
                name: 'Third question in first section',
                type: QuestionTypeShortText::class,
                horizontal_rank: 2,
            );
        $form = $this->createForm($form_builder);
        $this->assertCount(
            4, // Form name + 3 question titles
            $form->listTranslationsHandlers()
        );
    }

    public function testTranslationTableEscapesItemNames(): void
    {
        // Arrange: create a form whose sections, comments and questions names contain HTML
        $payload = '<img src="x" onerror="alert(1)">';
        $form_builder = (new FormBuilder())
            ->addSection("Section $payload")
            ->addQuestion("Question $payload", QuestionTypeShortText::class)
            ->addSection("Other section $payload")
            ->addComment("Comment $payload");
        $form = $this->createForm($form_builder);
        $this->addTranslationToForm($form, 'fr_FR', Form::TRANSLATION_KEY_NAME, 'Form name in fr_FR');

        // Act: render the translation modal content
        $crawler = $this->getTranslationModalContent($form, 'fr_FR');

        // Assert: the names are displayed as text, not interpreted as HTML
        $this->assertCount(0, $crawler->filter('img[onerror]'));
        $categories = $crawler
            ->filter('[data-glpi-form-translations-subtitle-row]')
            ->each(fn(Crawler $node) => $node->text());
        $this->assertContains("Sections: Section $payload", $categories);
        $this->assertContains("Questions: Question $payload", $categories);
        $this->assertContains("Sections: Other section $payload", $categories);
        $this->assertContains("Comments: Comment $payload", $categories);
    }

    public function createFormWithTranslations(): Form
    {
        $form_builder = (new FormBuilder())
            ->addSection('First Section')
            ->addComment('First comment in first section')
            ->addQuestion(
                'First question in first section',
                QuestionTypeShortText::class
            )
            ->addSection('Second Section')
            ->addQuestion(
                'First question in second section',
                QuestionTypeDropdown::class,
                '',
                json_encode((new QuestionTypeDropdownExtraDataConfig([
                    '123456789' => 'Option 1',
                    '987654321' => 'Option 2',
                ]))->jsonSerialize())
            );

        $form = $this->createForm($form_builder);

        $handlers = $form->listTranslationsHandlers();
        array_walk_recursive(
            $handlers,
            function ($handler): void {
                $this->addTranslationToForm(
                    $handler->getItem(),
                    'fr_FR',
                    $handler->getKey(),
                    $handler->getKey() . ' in fr_FR'
                );

                $this->addTranslationToForm(
                    $handler->getItem(),
                    'es_ES',
                    $handler->getKey(),
                    $handler->getKey() . ' in es_ES'
                );
            }
        );

        return $form;
    }

    public function testTranslationsCascadeDeleteWhenDeletingTranslatableElements()
    {
        $form = $this->createFormWithTranslations();

        // Get all translatable handlers before deletion
        $handlers = $form->listTranslationsHandlers();
        $translation_items = [];

        // Collect all translated items and their translations
        array_walk_recursive(
            $handlers,
            function ($handler) use (&$translation_items): void {
                $translations = FormTranslation::getTranslationsForItem($handler->getItem());
                if (!empty($translations)) {
                    $translation_items[] = $handler->getItem();
                }
            }
        );

        // Verify that we have translations before deletion
        $this->assertNotEmpty($translation_items, 'No translations found to test cascade deletion');

        // Delete the form
        $success = $form->delete(['id' => $form->getID()], true); // Force purge
        $this->assertTrue($success, "Failed to delete form with ID " . $form->getID());

        // Verify that all translations have been cascade deleted
        foreach ($translation_items as $item) {
            $item_type = $item->getType();
            $item_id = $item->getID();

            // Verify that all translations for this item have been cascade deleted
            $remaining_translations = FormTranslation::getTranslationsForItem($item);
            $this->assertEmpty(
                $remaining_translations,
                "Translations were not cascade deleted for {$item_type} {$item_id}. Found " . count($remaining_translations) . " remaining translations."
            );

            // Also verify by direct database query
            $translation_count = countElementsInTable(
                FormTranslation::getTable(),
                [
                    FormTranslation::$itemtype => $item_type,
                    FormTranslation::$items_id => $item_id,
                ]
            );
            $this->assertEquals(
                0,
                $translation_count,
                "Database still contains {$translation_count} translations for deleted {$item_type} {$item_id}"
            );
        }
    }

    public static function defaultValueTranslationsProvider(): iterable
    {
        $types = QuestionTypesManager::getInstance()->getQuestionTypes();
        foreach ($types as $type) {
            if ($type instanceof TranslationAwareQuestionType) {
                // Manually set specific extra data, we can't compute it
                // automatically
                $extra_data = match (true) {
                    default => null,
                    $type instanceof AbstractQuestionTypeSelectable => new QuestionTypeSelectableExtraDataConfig(options: []),
                };

                yield [
                    'type' => $type,
                    'extra_data' => $extra_data !== null ? json_encode($extra_data) : $extra_data,
                ];
            }
        }
    }

    /**
     * Create a form with a question and add a translation for the form name.
     *
     * @param TranslationAwareQuestionType $type
     * @param string $default_value
     * @param string|null $extra_data
     * @return Form
     */
    private function createFormWithQuestionAndTranslation(
        TranslationAwareQuestionType $type,
        string $default_value,
        ?string $extra_data
    ): Form {
        $builder = new FormBuilder("My form");
        $builder->addQuestion("My question", $type::class, $default_value, $extra_data);
        $form = $this->createForm($builder);

        $this->addTranslationToForm(
            $form,
            'fr_FR',
            Form::TRANSLATION_KEY_NAME,
            'My form in fr_FR',
        );

        return $form;
    }

    /**
     * Get the content of the translation modal of the given language, as loaded on demand.
     */
    private function getTranslationModalContent(Form $form, string $language): Crawler
    {
        $this->login();
        $controller = new GetFormTranslationController();
        $response = $controller->__invoke(new Request(), $form->getID(), $language);

        return new Crawler($response->getContent());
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
            $row = $crawler->filter('tbody tr')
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

    #[DataProvider('defaultValueTranslationsProvider')]
    public function testEmptyDefaultValuesAreNotListed(
        TranslationAwareQuestionType $type,
        ?string $extra_data,
    ): void {
        // Arrange: create a form with a question without default value
        $form = $this->createFormWithQuestionAndTranslation($type, "", $extra_data);

        // Act: get translations handler for the question
        $question = Question::getById($this->getQuestionId($form, "My question"));
        $handlers = $type->listTranslationsHandlers($question);

        $crawler = $this->getTranslationModalContent($form, 'fr_FR');

        // Assert: no default value handler should be listed when value is empty
        $this->assertHandlersInTranslationTable(
            $handlers,
            $crawler,
            0,
            "Translation row should not be listed as the default value is empty."
        );
    }

    #[DataProvider('defaultValueTranslationsProvider')]
    public function testNonEmptyDefaultValuesAreListed(
        TranslationAwareQuestionType $type,
        ?string $extra_data,
    ): void {
        // Arrange: create a form with a question with a non-empty default value
        $form = $this->createFormWithQuestionAndTranslation($type, "Default value", $extra_data);

        // Act: get translations handler for the question
        $question = Question::getById($this->getQuestionId($form, "My question"));
        $handlers = $type->listTranslationsHandlers($question);

        $crawler = $this->getTranslationModalContent($form, 'fr_FR');

        // Assert: default value handler should be listed when value is not empty
        $this->assertHandlersInTranslationTable(
            $handlers,
            $crawler,
            1,
            "Translation row should be listed as the default value is not empty."
        );
    }

    #[DataProvider('defaultValueTranslationsProvider')]
    public function testEmptyDefaultValuesWithExistingTranslationAreListed(
        TranslationAwareQuestionType $type,
        ?string $extra_data,
    ): void {
        // Arrange: create a form with a question without default value
        $form = $this->createFormWithQuestionAndTranslation($type, "", $extra_data);

        // Arrange: add translation for the question's default value
        $question = Question::getById($this->getQuestionId($form, "My question"));
        $handlers = $type->listTranslationsHandlers($question);

        foreach ($handlers as $handler) {
            $this->addTranslationToForm(
                $handler->getItem(),
                'fr_FR',
                $handler->getKey(),
                'Translated default value in fr_FR',
            );
        }

        $crawler = $this->getTranslationModalContent($form, 'fr_FR');

        // Assert: default value handler should be listed even if original value is empty
        // because a translation already exists
        $this->assertHandlersInTranslationTable(
            $handlers,
            $crawler,
            1,
            "Translation row should be listed as a translation exists even though the original default value is empty."
        );

        // Arrange: delete the added translation to clean up
        foreach ($handlers as $handler) {
            $translation = FormTranslation::getForItemKeyAndLanguage(
                $handler->getItem(),
                $handler->getKey(),
                'fr_FR'
            );
            $translation->delete($translation->fields, true);
        }

        $crawler = $this->getTranslationModalContent($form, 'fr_FR');

        // Assert: default value handler should not be listed anymore
        $this->assertHandlersInTranslationTable(
            $handlers,
            $crawler,
            0,
            "Translation row should not be listed as the original default value is empty and the translation has been deleted."
        );
    }

    public function testTranslationCannotBeMovedToANonUpdatableForm(): void
    {
        $this->login();

        $form_a = $this->createForm(
            (new FormBuilder('Form A'))
                ->setEntitiesId(getItemByTypeName('Entity', '_test_child_1', true))
                ->setIsRecursive(0)
        );
        $form_b = $this->createForm(
            (new FormBuilder('Form B'))
                ->setEntitiesId(getItemByTypeName('Entity', '_test_child_2', true))
                ->setIsRecursive(0)
        );
        $this->addTranslationToForm($form_a, 'fr_FR', Form::TRANSLATION_KEY_NAME, 'Formulaire A');
        $translation_id = FormTranslation::getForItemKeyAndLanguage($form_a, Form::TRANSLATION_KEY_NAME, 'fr_FR')->getID();

        // Only the entity of form A is visible
        $this->setEntity('_test_child_1', false);

        $input = [
            'id'           => $translation_id,
            'itemtype'     => Form::class,
            'items_id'     => $form_b->getID(),
            'key'          => Form::TRANSLATION_KEY_NAME,
            'language'     => 'fr_FR',
            'translations' => ['one' => 'Injected text'],
        ];

        // Rights checks done by the controllers
        $this->assertFalse((new FormTranslation())->can(-1, CREATE, $input));
        $translation = new FormTranslation();
        $this->assertTrue($translation->can($translation_id, UPDATE, $input));

        $this->assertFalse($translation->update($input));

        // The translation is still attached to form A, unchanged
        $translation = FormTranslation::getById($translation_id);
        $this->assertSame(Form::class, $translation->fields['itemtype']);
        $this->assertSame($form_a->getID(), $translation->fields['items_id']);
        $this->assertSame('Formulaire A', $translation->getTranslation());
        $this->assertNull(FormTranslation::getForItemKeyAndLanguage($form_b, Form::TRANSLATION_KEY_NAME, 'fr_FR'));
    }

    public static function translationUpdateProvider(): iterable
    {
        yield 'only translations' => [false];
        yield 'with own itemtype/items_id' => [true];
    }

    #[DataProvider('translationUpdateProvider')]
    public function testTranslationTextCanBeUpdated(bool $with_parent_fields): void
    {
        $this->login();

        $form = $this->createForm(
            (new FormBuilder('Form A'))
                ->setEntitiesId(getItemByTypeName('Entity', '_test_child_1', true))
                ->setIsRecursive(0)
        );
        $this->addTranslationToForm($form, 'fr_FR', Form::TRANSLATION_KEY_NAME, 'Formulaire A');
        $translation_id = FormTranslation::getForItemKeyAndLanguage($form, Form::TRANSLATION_KEY_NAME, 'fr_FR')->getID();

        $this->setEntity('_test_child_1', false);

        $input = [
            'id'           => $translation_id,
            'translations' => ['one' => 'Formulaire A modifié'],
        ];
        if ($with_parent_fields) {
            $input += [
                'itemtype' => Form::class,
                'items_id' => $form->getID(),
                'key'      => Form::TRANSLATION_KEY_NAME,
            ];
        }

        $translation = new FormTranslation();
        $this->assertTrue($translation->can($translation_id, UPDATE, $input));
        $this->assertTrue($translation->update($input));

        $translation = FormTranslation::getById($translation_id);
        $this->assertSame($form->getID(), $translation->fields['items_id']);
        $this->assertSame('Formulaire A modifié', $translation->getTranslation());
    }
}
