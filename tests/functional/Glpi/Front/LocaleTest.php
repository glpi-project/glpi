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

namespace tests\units\Glpi\Front;

use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class LocaleTest extends DbTestCase
{
    public static function frontLocaleFileProvider(): iterable
    {
        yield ['en_GN', 'Active'];
        yield ['fr_FR', 'Activé'];
    }

    #[DataProvider('frontLocaleFileProvider')]
    public function testFrontLocaleFile(string $locale, string $expected): void
    {
        global $TRANSLATE;

        // Arrange: load languages
        $TRANSLATE->addTranslationFile('gettext', GLPI_I18N_DIR . '/en_GB.mo', 'glpi', 'en_GB');
        $TRANSLATE->addTranslationFile('gettext', GLPI_I18N_DIR . '/fr_FR.mo', 'glpi', 'fr_FR');

        // Act: render locale file
        $_GET['lang'] = $locale;
        $_GET['domain'] = 'glpi';
        ob_start();
        include(GLPI_ROOT . '/front/locale.php');
        $locales = ob_get_clean();

        // Assert: locales should be translated to expected string
        $locales = json_decode($locales, true);
        $this->assertEquals($expected, $locales['Active']);
    }

    public function testPositionalPlaceholdersAreEscapedLikeTheJsLookup(): void
    {
        global $TRANSLATE;

        // Arrange: load language
        $TRANSLATE->addTranslationFile('gettext', GLPI_I18N_DIR . '/fr_FR.mo', 'glpi', 'fr_FR');

        // Act: render locale file
        $_GET['lang'] = 'fr_FR';
        $_GET['domain'] = 'glpi';
        ob_start();
        include(GLPI_ROOT . '/front/locale.php');
        $locales = json_decode(ob_get_clean(), true);

        // Assert: `__()` looks up `%%1$d` (see `escape_msgid()` in `lib/bundles/base.js`), so the messages must match it
        $this->assertArrayNotHasKey('Compare revisions %1$d and %2$d', $locales);
        $this->assertEquals('Comparer les révisions %%1$d et %%2$d', $locales['Compare revisions %%1$d and %%2$d']);
        $this->assertEquals(
            ['%%1$s gabarit', '%%1$s gabarits', '%%1$s gabarits'],
            $locales['%%1$s template']
        );

        // Assert: `_x()` does not escape the context
        $this->assertEquals('%%1$s pages restantes', $locales["%1\$s remaining page\x04%%1\$s remaining pages"]);

        // Assert: other messages are left as is
        $this->assertEquals('Activé', $locales['Active']);
    }
}
