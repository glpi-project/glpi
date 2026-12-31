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

use Document;
use DocumentCategory;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Tests\DbTestCase;
use Throwable;

use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class DropdownRubDocumentAjaxTest extends DbTestCase
{
    /**
     * @param array<string, mixed> $post
     */
    private function callAjax(array $post): string
    {
        $_POST = $post;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/dropdownRubDocument.php';
            return ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            $_POST = [];
        }
    }

    public function testDeniedWithoutDocumentCanViewRight(): void
    {
        $this->login();
        $cat = $this->createItem(DocumentCategory::class, [
            'name' => 'QA Rub ' . __FUNCTION__,
        ]);
        $this->createItem(Document::class, [
            'name'                  => 'Secret Doc ' . __FUNCTION__,
            'documentcategories_id' => $cat->getID(),
            'entities_id'           => $this->getTestRootEntity(true),
        ]);

        // Stay on central interface, but remove document READ right
        $_SESSION['glpiactiveprofile']['document'] = 0;
        $this->assertFalse(Document::canView());

        $this->expectException(AccessDeniedHttpException::class);
        $this->callAjax([
            'rubdoc' => $cat->getID(),
            'myname' => 'qa_doc',
            'rand'   => 1234,
            'entity' => $this->getTestRootEntity(true),
        ]);
    }

    public function testAuthorizedUserCanRenderDocumentDropdown(): void
    {
        $this->login();
        $cat = $this->createItem(DocumentCategory::class, [
            'name' => 'QA Rub ' . __FUNCTION__,
        ]);
        $this->assertTrue(Document::canView());

        $output = $this->callAjax([
            'rubdoc' => $cat->getID(),
            'myname' => 'qa_doc',
            'rand'   => 1234,
            'entity' => $this->getTestRootEntity(true),
        ]);

        $this->assertStringContainsString('qa_doc', $output);
        $this->assertStringContainsString('getDropdownValue.php', $output);
    }
}
