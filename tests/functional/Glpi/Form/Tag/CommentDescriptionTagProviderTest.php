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

namespace tests\units\Glpi\Form\Tag;

use Glpi\Form\AnswersSet;
use Glpi\Form\Comment;
use Glpi\Form\Form;
use Glpi\Form\Tag\CommentDescriptionTagProvider;
use Glpi\Form\Tag\FormTagsManager;
use Glpi\Form\Tag\Tag;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;

final class CommentDescriptionTagProviderTest extends DbTestCase
{
    use FormTesterTrait;

    public function testGetTagsForFormWithoutSections(): void
    {
        $form = $this->createForm(new FormBuilder());
        $this->checkTestGetTags($form, []);
    }

    public function testGetTagsForFormWithSections(): void
    {
        $form = $this->getFormWithComments();
        $this->checkTestGetTags($form, [
            new Tag(
                label: 'Comment description: First comment description',
                value: $this->getCommentId($form, 'First comment title'),
                provider: new CommentDescriptionTagProvider(),
            ),
            new Tag(
                label: 'Comment description: Second comment description',
                value: $this->getCommentId($form, 'Second comment title'),
                provider: new CommentDescriptionTagProvider(),
            ),
        ]);
    }

    public function testGetTagsUsesPlainTextDescriptionAsLabel(): void
    {
        $builder = new FormBuilder();
        $builder->addComment(
            "Formatted comment title",
            '<div style="border: 1px solid;"><span style="color: #2f3e7d;">Service d&#039;affectation : '
            . '<strong>(AC) - Agence comptable</strong></span><br /><span>Valideur : <strong>M. Martin</strong></span></div>'
            . '<p>Fin du bloc</p>'
        );
        $form = $this->createForm($builder);

        $this->checkTestGetTags($form, [
            new Tag(
                label: "Comment description: Service d'affectation : (AC) - Agence comptable Valideur : M. Martin Fin du bloc",
                value: $this->getCommentId($form, 'Formatted comment title'),
                provider: new CommentDescriptionTagProvider(),
            ),
        ]);
    }

    public function testTagsCanBeFilteredOnTheEndOfALongDescription(): void
    {
        $builder = new FormBuilder();
        $builder->addComment("Long comment title", '<p>' . str_repeat('a ', 100) . '<strong>payroll</strong></p>');
        $form = $this->createForm($builder);

        $tags = (new FormTagsManager())->getTags($form, 'payroll');
        $this->assertEquals([
            new Tag(
                label: 'Comment description: ' . str_repeat('a ', 100) . 'payroll',
                value: $this->getCommentId($form, 'Long comment title'),
                provider: new CommentDescriptionTagProvider(),
            ),
        ], array_values($tags));
    }

    public function testGetTagsWithNullDescription(): void
    {
        global $DB;

        $builder = new FormBuilder();
        $builder->addComment("Empty comment title", "");
        $form = $this->createForm($builder);
        $comment_id = $this->getCommentId($form, 'Empty comment title');
        $DB->update(Comment::getTable(), ['description' => null], ['id' => $comment_id]);

        // Reload the form so its comments are read again from the database
        $this->checkTestGetTags(Form::getById($form->getID()), [
            new Tag(
                label: 'Comment description: ',
                value: $comment_id,
                provider: new CommentDescriptionTagProvider(),
            ),
        ]);
    }

    private function checkTestGetTags(Form $form, array $expected): void
    {
        $tagProvider = new CommentDescriptionTagProvider();
        $tags = $tagProvider->getTags($form);
        $this->assertEquals($expected, $tags);
    }

    public function testGetTagContentForValueUsingInvalidValue(): void
    {
        $this->checkGetTagContentForValue('not a valid question id', '');
    }

    public function testGetTagContentForValueUsingFormWithSections(): void
    {
        $form = $this->getFormWithComments();
        $this->checkGetTagContentForValue(
            $this->getCommentId($form, 'First comment title'),
            'First comment description'
        );
        $this->checkGetTagContentForValue(
            $this->getCommentId($form, 'Second comment title'),
            'Second comment description'
        );
    }

    public function testGetTagContentForValueUsingTranslation(): void
    {
        $form = $this->getFormWithComments();
        $comment = Comment::getById($this->getCommentId($form, 'First comment title'));
        $this->addTranslationToForm(
            $comment,
            'fr_FR',
            Comment::TRANSLATION_KEY_DESCRIPTION,
            'Description du premier commentaire'
        );

        $original_language = $_SESSION['glpilanguage'];
        try {
            $_SESSION['glpilanguage'] = 'fr_FR';
            $this->checkGetTagContentForValue(
                $this->getCommentId($form, 'First comment title'),
                'Description du premier commentaire'
            );

            $_SESSION['glpilanguage'] = 'de_DE'; // No translation, falls back to original
            $this->checkGetTagContentForValue(
                $this->getCommentId($form, 'First comment title'),
                'First comment description'
            );
        } finally {
            $_SESSION['glpilanguage'] = $original_language;
        }
    }

    private function checkGetTagContentForValue(
        string $value,
        string $expected_content
    ): void {
        $tag_provider = new CommentDescriptionTagProvider();

        $computed_content = $tag_provider->getTagContentForValue(
            $value,
            new AnswersSet(), // Answers don't (yet) matter for this provider.
        );
        $this->assertEquals($expected_content, $computed_content);
    }

    private function getFormWithComments(): Form
    {
        $builder = new FormBuilder();
        $builder->addComment("First comment title", "First comment description");
        $builder->addComment("Second comment title", "Second comment description");
        return $this->createForm($builder);
    }
}
