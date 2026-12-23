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

use Glpi\Application\View\ScriptType;
use Glpi\Exception\RedirectException;
use Glpi\Security\ContentSecurityPolicy\CspState;
use Glpi\Security\ContentSecurityPolicy\NonceContext;
use Glpi\Tests\CspTesterTrait;
use Glpi\Tests\DbTestCase;
use Glpi\Toolbox\FrontEnd;
use GlpiPlugin\Tester\MyPsr4Class;
use Html;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use Toolbox;

use function Safe\file_put_contents;
use function Safe\glob;
use function Safe\mkdir;
use function Safe\mktime;
use function Safe\ob_get_clean;
use function Safe\ob_start;
use function Safe\preg_replace;
use function Safe\rmdir;
use function Safe\touch;
use function Safe\unlink;

class HtmlTest extends DbTestCase
{
    use CspTesterTrait;

    /**
     * Temporary directories created in the `public` directory, removed after each test.
     *
     * @var string[]
     */
    private array $public_tmp_dirs = [];

    public function tearDown(): void
    {
        foreach ($this->public_tmp_dirs as $dir) {
            foreach (glob($dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        $this->public_tmp_dirs = [];

        parent::tearDown();
    }

    public function testConvDate()
    {
        $this->assertNull(Html::convDate(null));
        $this->assertNull(Html::convDate('null'));
        $this->assertNull(Html::convDate('NULL'));
        $this->assertNull(Html::convDate(''));
        $this->assertNull(Html::convDate('0000-00-00'));
        $this->assertNull(Html::convDate('0000-00-00 00:00:00'));

        $mydate = date('Y-m-d H:i:s');

        $expected = date('Y-m-d');
        unset($_SESSION['glpidate_format']);
        $this->assertSame($expected, Html::convDate($mydate));
        $_SESSION['glpidate_format'] = 0;
        $this->assertSame($expected, Html::convDate($mydate));

        $this->assertSame($expected, Html::convDate(date('Y-m-d')));

        $expected = date('d-m-Y');
        $this->assertSame($expected, Html::convDate($mydate, 1));

        $expected = date('m-d-Y');
        $this->assertSame($expected, Html::convDate($mydate, 2));

        // Check type casting when session property is not an int
        $_SESSION['glpidate_format'] = '1';
        $this->assertSame(date('d-m-Y'), Html::convDate($mydate, 1));
        $_SESSION['glpidate_format'] = '2';
        $this->assertSame(date('m-d-Y'), Html::convDate($mydate, 2));

        $expected_error = 'Failed to parse time string (not a date) at position 0 (n): The timezone could not be found in the database';
        $this->assertSame('not a date', Html::convDate('not a date', 2));
        $this->hasPhpLogRecordThatContains($expected_error, LogLevel::ERROR);
    }

    public function testConvDateTime()
    {
        $this->assertNull(Html::convDateTime(null));
        $this->assertNull(Html::convDateTime('null'));
        $this->assertNull(Html::convDateTime('NULL'));

        $timestamp = time();

        $mydate = date('Y-m-d H:i:s', $timestamp);

        $expected = date('Y-m-d H:i', $timestamp);
        $this->assertSame($expected, Html::convDateTime($mydate));

        $expected = date('Y-m-d H:i:s', $timestamp);
        $this->assertSame($expected, Html::convDateTime($mydate, null, true));

        $expected = date('d-m-Y H:i', $timestamp);
        $this->assertSame($expected, Html::convDateTime($mydate, 1));

        $expected = date('d-m-Y H:i:s', $timestamp);
        $this->assertSame($expected, Html::convDateTime($mydate, 1, true));

        $expected = date('m-d-Y H:i', $timestamp);
        $this->assertSame($expected, Html::convDateTime($mydate, 2));

        $expected = date('m-d-Y H:i:s', $timestamp);
        $this->assertSame($expected, Html::convDateTime($mydate, 2, true));
    }

    public function testCleanInputText()
    {
        $origin = 'This is a \'string\' with some "replacements" needed, but not « others »!';
        $expected = 'This is a &#039;string&#039; with some &quot;replacements&quot; needed, but not « others »!';
        $this->assertSame($expected, @Html::cleanInputText($origin));
    }

    public function cleanParametersURL()
    {
        $url = 'http://host/glpi/path/to/file.php?var1=2&var2=3';
        $expected = 'http://host/glpi/path/to/file.php';
        $this->assertSame($expected, Html::cleanParametersURL($url));
    }

    public function testResume_text()
    {
        $origin = 'This is a very long string which will be truncated by a dedicated method. '
         . 'If the string is not truncated, well... We\'re wrong and got a very serious issue in our codebase!'
         . 'And if the string has been correctly truncated, well... All is ok then, let\'s show if all the other tests are OK :)';
        $expected = 'This is a very long string which will be truncated by a dedicated method. '
         . 'If the string is not truncated, well... We&#039;re wrong and got a very serious issue in our codebase!'
         . 'And if the string has been correctly truncated, well... All is ok then, let&#039;s show i&nbsp;(...)';
        $this->assertSame($expected, Html::resume_text($origin));

        $origin = 'A string that is longer than 10 characters.';
        $expected = 'A string t&nbsp;(...)';
        $this->assertSame($expected, Html::resume_text($origin, 10));

        $origin = 'A string that contains HTML special chars like >, < and &, and some text that should be truncated.';
        $expected = 'A string that contains HTML special chars like &gt;, &lt; and &amp;, a&nbsp;(...)';
        $this->assertSame($expected, Html::resume_text($origin, 60));

        $origin = 'A string that contains HTML special chars like >, < and &, and some text that should NOT be truncated.';
        $expected = 'A string that contains HTML special chars like &gt;, &lt; and &amp;, and some text that should NOT be truncated.';
        $this->assertSame($expected, Html::resume_text($origin, 1500));
    }

    public function testFormatNumber()
    {
        $_SESSION['glpinumber_format'] = 0;
        $origin = '';
        $expected = '0.00';
        $this->assertSame($expected, Html::formatNumber($origin));

        $origin = '1207.3';

        $expected = '1 207.30';
        $this->assertSame($expected, Html::formatNumber($origin));

        $expected = '1207.30';
        $this->assertSame($expected, Html::formatNumber($origin, true));

        $origin = 124556.693;
        $expected = '124 556.69';
        $this->assertSame($expected, Html::formatNumber($origin));

        $origin = 120.123456789;

        $expected = '120.12';
        $this->assertSame($expected, Html::formatNumber($origin));

        $expected = '120.12346';
        $this->assertSame($expected, Html::formatNumber($origin, false, 5));

        $expected = '120';
        $this->assertSame($expected, Html::formatNumber($origin, false, 0));

        $origin = 120.999;
        $expected = '121.00';
        $this->assertSame($expected, Html::formatNumber($origin));
        $expected = '121';
        $this->assertSame($expected, Html::formatNumber($origin, false, 0));

        $this->assertSame('-', Html::formatNumber('-'));

        $_SESSION['glpinumber_format'] = 2;

        $origin = '1207.3';
        $expected = '1 207,30';
        $this->assertSame($expected, Html::formatNumber($origin));

        $_SESSION['glpinumber_format'] = 3;

        $origin = '1207.3';
        $expected = '1207.30';
        $this->assertSame($expected, Html::formatNumber($origin));

        $_SESSION['glpinumber_format'] = 4;

        $origin = '1207.3';
        $expected = '1207,30';
        $this->assertSame($expected, Html::formatNumber($origin));

        $_SESSION['glpinumber_format'] = 1337;
        $origin = '1207.3';

        $expected = '1,207.30';
        $this->assertSame($expected, Html::formatNumber($origin));
    }

    public function testTimestampToString()
    {
        $expected = '0 seconds';
        $this->assertSame($expected, Html::timestampToString(null));
        $this->assertSame($expected, Html::timestampToString(''));
        $this->assertSame($expected, Html::timestampToString(0));

        $tstamp = 57226;
        $expected = '15 hours 53 minutes 46 seconds';
        $this->assertSame($expected, Html::timestampToString($tstamp));

        $tstamp = -57226;
        $expected = '- 15 hours 53 minutes 46 seconds';
        $this->assertSame($expected, Html::timestampToString($tstamp));

        $tstamp = 1337;
        $expected = '22 minutes 17 seconds';
        $this->assertSame($expected, Html::timestampToString($tstamp));

        $expected = '22 minutes';
        $this->assertSame($expected, Html::timestampToString($tstamp, false));

        $tstamp = 54;
        $expected = '54 seconds';
        $this->assertSame($expected, Html::timestampToString($tstamp));
        $this->assertSame($expected, Html::timestampToString($tstamp, false));

        $tstamp = 157226;
        $expected = '1 days 19 hours 40 minutes 26 seconds';
        $this->assertSame($expected, Html::timestampToString($tstamp));

        $expected = '1 days 19 hours 40 minutes';
        $this->assertSame($expected, Html::timestampToString($tstamp, false));

        $expected = '43 hours 40 minutes 26 seconds';
        $this->assertSame($expected, Html::timestampToString($tstamp, true, false));

        $expected = '43 hours 40 minutes';
        $this->assertSame($expected, Html::timestampToString($tstamp, false, false));
    }

    public function testGetMenuInfos()
    {
        $menu = Html::getMenuInfos();
        $this->assertSame(8, count($menu));

        $expected = [
            'assets',
            'helpdesk',
            'management',
            'tools',
            'plugins',
            'admin',
            'config',
            'preference',
        ];
        $this->assertSame($expected, array_keys($menu));

        $expected = [
            'Computer',
            'Monitor',
            'Software',
            'NetworkEquipment',
            'Peripheral',
            'Printer',
            'CartridgeItem',
            'ConsumableItem',
            'Phone',
            'Rack',
            'Enclosure',
            'PDU',
            'PassiveDCEquipment',
            'Unmanaged',
            'Cable',
            'Glpi\CustomAsset\Test01Asset',
            'Glpi\CustomAsset\Test02Asset',
            'Item_DeviceSimcard',
        ];
        $this->assertSame('Assets', $menu['assets']['title']);
        $this->assertSame($expected, $menu['assets']['types']);

        $expected = [
            'Ticket',
            'Glpi\Form\ServiceCatalog\ServiceCatalog',
            'Problem',
            'Change',
            'Planning',
            'Stat',
            'TicketRecurrent',
            'RecurrentChange',
        ];
        $this->assertSame('Assistance', $menu['helpdesk']['title']);
        $this->assertSame($expected, $menu['helpdesk']['types']);

        $expected = [
            'SoftwareLicense',
            'Budget',
            'Supplier',
            'Contact',
            'Contract',
            'Document',
            'Line',
            'Certificate',
            'Datacenter',
            'Cluster',
            'Domain',
            'Appliance',
            'Database',
        ];
        $this->assertSame('Management', $menu['management']['title']);
        $this->assertSame($expected, $menu['management']['types']);

        $expected = [
            'Project',
            'Reminder',
            'RSSFeed',
            'KnowbaseItem',
            'ReservationItem',
            'Report',
            'SavedSearch',
            'Impact',
        ];
        $this->assertSame('Tools', $menu['tools']['title']);
        $this->assertSame($expected, $menu['tools']['types']);

        $expected = [];
        $this->assertSame('Plugins', $menu['plugins']['title']);
        $this->assertSame($expected, $menu['plugins']['types']);

        $expected = [
            'User',
            'Group',
            'Entity',
            'Rule',
            'Profile',
            'QueuedNotification',
            'Glpi\System\Log\LogViewer',
            'Glpi\Inventory\Inventory',
            'Glpi\Form\Form',
        ];
        $this->assertSame('Administration', $menu['admin']['title']);
        $this->assertSame($expected, $menu['admin']['types']);

        $expected = [
            'Glpi\Asset\AssetDefinition',
            'CommonDropdown',
            'CommonDevice',
            'Notification',
            'Webhook',
            'SLM',
            'Config',
            'FieldUnicity',
            'CronTask',
            'Auth',
            'OAuthClient',
            'MailCollector',
            'Link',
            'Plugin',
        ];
        $this->assertSame('Setup', $menu['config']['title']);
        $this->assertSame($expected, $menu['config']['types']);

        $this->assertSame('My settings', $menu['preference']['title']);
        $this->assertArrayNotHasKey('types', $menu['preference']);
        $this->assertSame('/front/preference.php', $menu['preference']['default']);
    }

    public function testGetCopyrightMessage()
    {
        $message = Html::getCopyrightMessage();
        $this->assertStringContainsString(GLPI_VERSION, $message);
        $this->assertStringContainsString(GLPI_YEAR, $message);

        $message = Html::getCopyrightMessage(false);
        $this->assertStringNotContainsString(GLPI_VERSION, $message);
        $this->assertStringContainsString(GLPI_YEAR, $message);
    }

    public function testGetPrefixedUrl(): void
    {
        global $CFG_GLPI;

        // GLPI installed at domain root
        $CFG_GLPI['root_doc'] = '';
        $this->assertSame('/css/styles.css', Html::getPrefixedUrl('css/styles.css'));
        $this->assertSame('/css/styles.css', Html::getPrefixedUrl('/css/styles.css'));

        // GLPI installed in a subfolder
        $CFG_GLPI['root_doc'] = '/subfolder';
        $this->assertSame('/subfolder/css/styles.css', Html::getPrefixedUrl('css/styles.css'));
        $this->assertSame('/subfolder/css/styles.css', Html::getPrefixedUrl('/css/styles.css'));
    }

    public function testCss()
    {
        global $CFG_GLPI;

        //fake files
        $fake_files = [
            'file.css',
            'file.min.css',
            'other.css',
            'other-min.css',
        ];
        // Files must be located in the `public` directory, as it is the one served by the web server
        $dir = '/' . uniqid('htmltest_', true);
        $fs_dir = GLPI_ROOT . '/public' . $dir;
        mkdir($fs_dir);
        $this->public_tmp_dirs[] = $fs_dir;
        $version_key = FrontEnd::getVersionCacheKey(GLPI_VERSION);
        $base_expected = '<link rel="stylesheet" type="text/css" href="'
         . $CFG_GLPI['root_doc'] . $dir . '/%url?v=' . $version_key . '" %attrs>';
        $base_attrs = 'media="all"';

        //create test files
        foreach ($fake_files as $fake_file) {
            touch($fs_dir . '/' . $fake_file);
        }

        //expect minified file
        $expected = str_replace(
            ['%url', '%attrs'],
            ['file.min.css', $base_attrs],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/file.css'));

        //explicitely require not minified file
        $expected = str_replace(
            ['%url', '%attrs'],
            ['file.css', $base_attrs],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/file.css', [], false));

        //activate debug mode: expect not minified file
        $_SESSION['glpi_use_mode'] = \Session::DEBUG_MODE;
        $expected = str_replace(
            ['%url', '%attrs'],
            ['file.css', $base_attrs],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/file.css'));

        //activate debug mode, only the minified file exists: expect minified file
        touch($fs_dir . '/minonly.min.css');
        $expected = str_replace(
            ['%url', '%attrs'],
            ['minonly.min.css', $base_attrs],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/minonly.css'));
        $_SESSION['glpi_use_mode'] = \Session::NORMAL_MODE;

        //expect original file
        $expected = str_replace(
            ['%url', '%attrs'],
            ['nofile.css', $base_attrs],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/nofile.css'));

        //expect original file
        $expected = str_replace(
            ['%url', '%attrs'],
            ['other.css', $base_attrs],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/other.css'));

        //expect original file
        $expected = str_replace(
            ['%url', '%attrs'],
            ['other-min.css', $base_attrs],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/other-min.css'));

        //expect minified file, print media
        $expected = str_replace(
            ['%url', '%attrs'],
            ['file.min.css', 'media="print"'],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/file.css', ['media' => 'print']));

        //expect minified file, screen media
        $expected = str_replace(
            ['%url', '%attrs'],
            ['file.min.css', $base_attrs],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/file.css', ['media' => '']));

        //expect minified file and specific version
        $fake_version = '0.0.1';
        $expected = str_replace(
            ['%url', '%attrs', $version_key],
            ['file.min.css', $base_attrs, FrontEnd::getVersionCacheKey($fake_version)],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/file.css', ['version' => $fake_version]));

        //expect minified file with added attributes
        $expected = str_replace(
            ['%url', '%attrs'],
            ['file.min.css', 'attribute="one" ' . $base_attrs],
            $base_expected
        );
        $this->assertSame($expected, Html::css($dir . '/file.css', ['attribute' => 'one']));
    }

    public function testScript()
    {
        global $CFG_GLPI;

        //fake files
        $fake_files = [
            'file.js',
            'file.min.js',
            'other.js',
            'other-min.js',
        ];
        // Files must be located in the `public` directory, as it is the one served by the web server
        $dir = '/' . uniqid('htmltest_', true);
        $fs_dir = GLPI_ROOT . '/public' . $dir;
        mkdir($fs_dir);
        $this->public_tmp_dirs[] = $fs_dir;
        $version_key = FrontEnd::getVersionCacheKey(GLPI_VERSION);
        $base_expected = '<script type="text/javascript" src="'
         . $CFG_GLPI['root_doc'] . $dir . '/%url?v=' . $version_key . '"'
         . ' nonce="' . NonceContext::getServiceInstance()->getNonce() . '"></script>';

        //create test files
        foreach ($fake_files as $fake_file) {
            touch($fs_dir . '/' . $fake_file);
        }

        //expect minified file
        $expected = str_replace(
            '%url',
            'file.min.js',
            $base_expected
        );
        $this->assertSame($expected, Html::script($dir . '/file.js'));

        //explicitely require not minified file
        $expected = str_replace(
            '%url',
            'file.js',
            $base_expected
        );
        $this->assertSame($expected, Html::script($dir . '/file.js', [], false));

        //activate debug mode: expect not minified file
        $_SESSION['glpi_use_mode'] = \Session::DEBUG_MODE;
        $expected = str_replace(
            '%url',
            'file.js',
            $base_expected
        );
        $this->assertSame($expected, Html::script($dir . '/file.js'));

        //activate debug mode, only the minified file exists: expect minified file
        touch($fs_dir . '/minonly.min.js');
        $expected = str_replace(
            '%url',
            'minonly.min.js',
            $base_expected
        );
        $this->assertSame($expected, Html::script($dir . '/minonly.js'));
        $_SESSION['glpi_use_mode'] = \Session::NORMAL_MODE;

        //expect original file
        $expected = str_replace(
            '%url',
            'nofile.js',
            $base_expected
        );
        $this->assertSame($expected, Html::script($dir . '/nofile.js'));

        //expect original file
        $expected = str_replace(
            '%url',
            'other.js',
            $base_expected
        );
        $this->assertSame($expected, Html::script($dir . '/other.js'));

        //expect original file
        $expected = str_replace(
            '%url',
            'other-min.js',
            $base_expected
        );
        $this->assertSame($expected, Html::script($dir . '/other-min.js'));

        //expect minified file and specific version
        $fake_version = '0.0.1';
        $expected = str_replace(
            ['%url', $version_key],
            ['file.min.js', FrontEnd::getVersionCacheKey($fake_version)],
            $base_expected
        );
        $this->assertSame($expected, Html::script($dir . '/file.js', ['version' => $fake_version]));
    }

    public static function pluginScriptProvider(): iterable
    {
        yield ['/plugins/tester/js/plugin_scripts_1.js', '/plugins/tester/js/plugin_scripts_1.min.js'];
        yield ['/marketplace/tester/js/plugin_scripts_1.js', '/marketplace/tester/js/plugin_scripts_1.min.js'];
        yield ['/plugins/tester/js/plugin_scripts_2.js', '/plugins/tester/js/plugin_scripts_2.js'];
        yield ['/plugins/unknown/js/plugin_scripts_1.js', '/plugins/unknown/js/plugin_scripts_1.js'];
    }

    #[DataProvider('pluginScriptProvider')]
    public function testScriptFromPlugin(string $path, string $expected_path): void
    {
        global $CFG_GLPI;

        $this->assertStringContainsString(
            'src="' . $CFG_GLPI['root_doc'] . $expected_path . '?v=',
            Html::script($path)
        );
    }

    public static function scriptBlockProvider(): iterable
    {
        yield 'default type' => [
            'type'     => null,
            'expected' => '<script type="text/javascript" nonce="{nonce}">console.log("test");</script>',
        ];
        yield 'javascript' => [
            'type'     => ScriptType::Javascript,
            'expected' => '<script type="text/javascript" nonce="{nonce}">console.log("test");</script>',
        ];
        yield 'module' => [
            'type'     => ScriptType::Module,
            'expected' => '<script type="module" nonce="{nonce}">console.log("test");</script>',
        ];
        yield 'importmap' => [
            'type'     => ScriptType::ImportMap,
            'expected' => '<script type="importmap" nonce="{nonce}">console.log("test");</script>',
        ];
    }

    #[DataProvider('scriptBlockProvider')]
    public function testScriptBlock(?ScriptType $type, string $expected): void
    {
        $nonce = NonceContext::getServiceInstance()->getNonce();
        $expected = \str_replace('{nonce}', \htmlescape($nonce), $expected);

        $script = 'console.log("test");';
        $result = $type === null
            ? Html::scriptBlock($script)
            : Html::scriptBlock($script, $type);

        $this->assertSame($expected, $result);
    }

    public function testManageRefreshPage()
    {
        //no session refresh, no args => no timer
        if (isset($_SESSION['glpirefresh_views'])) {
            unset($_SESSION['glpirefresh_views']);
        }

        $base_script = Html::scriptBlock("window.setInterval(function() {
               ##CALLBACK##
            }, ##TIMER##);");

        $expected = '';
        $message = Html::manageRefreshPage();
        $this->assertSame($expected, $message);

        //Set session refresh to one minute
        $_SESSION['glpirefresh_views'] = 1;
        $expected = str_replace("##CALLBACK##", "window.location.reload()", $base_script);
        $expected = str_replace("##TIMER##", 1 * MINUTE_TIMESTAMP * 1000, $expected);
        $message = Html::manageRefreshPage();
        $this->assertSame($expected, $message);

        $expected = str_replace("##CALLBACK##", '$(\'#mydiv\').remove();', $base_script);
        $expected = str_replace("##TIMER##", 1 * MINUTE_TIMESTAMP * 1000, $expected);
        $message = Html::manageRefreshPage(false, '$(\'#mydiv\').remove();');
        $this->assertSame($expected, $message);

        $expected = str_replace("##CALLBACK##", "window.location.reload()", $base_script);
        $expected = str_replace("##TIMER##", 3 * MINUTE_TIMESTAMP * 1000, $expected);
        $message = Html::manageRefreshPage(3);
        $this->assertSame($expected, $message);

        $expected = str_replace("##CALLBACK##", '$(\'#mydiv\').remove();', $base_script);
        $expected = str_replace("##TIMER##", 3 * MINUTE_TIMESTAMP * 1000, $expected);
        $message = Html::manageRefreshPage(3, '$(\'#mydiv\').remove();');
        $this->assertSame($expected, $message);
    }

    public function testGenerateMenuSession()
    {
        //login to get session
        $auth = new \Auth();
        $this->assertTrue($auth->login(TU_USER, TU_PASS, true));

        $menu = Html::generateMenuSession(true);

        $this->assertArrayHasKey('glpimenu', $_SESSION);

        $this->assertSame($menu, $_SESSION['glpimenu']);

        foreach ($menu as $menu_entry) {
            $this->assertArrayHasKey('title', $menu_entry);

            if (isset($menu_entry['content'])) {
                $this->assertArrayHasKey('types', $menu_entry);

                foreach ($menu_entry['content'] as $submenu_label => $submenu) {
                    if ($submenu_label === 'is_multi_entries') {
                        continue;
                    }

                    $this->assertArrayHasKey('title', $submenu);
                    $this->assertArrayHasKey('page', $submenu);
                }
            }
        }
    }

    public function testFuzzySearch()
    {
        //login to get session
        $auth = new \Auth();
        $this->assertTrue($auth->login(TU_USER, TU_PASS, true));

        // init menu
        Html::generateMenuSession(true);

        // test retrieving entries
        $entries = Html::getMenuFuzzySearchList();
        $this->assertGreaterThan(5, count($entries));

        foreach ($entries as $entry) {
            $this->assertArrayHasKey('title', $entry);
            $this->assertArrayHasKey('url', $entry);
        }
    }

    public function testEntitiesDeep()
    {
        $value = 'Should be \' "escaped" éè!';
        $expected = 'Should be &#039; &quot;escaped&quot; &eacute;&egrave;!';
        $result = @Html::entities_deep($value);
        $this->assertSame($expected, $result);

        $result = @Html::entities_deep([$value, $value, $value]);
        $this->assertSame([$expected, $expected, $expected], $result);
    }

    public function testCleanParametersURL()
    {
        $url = 'http://perdu.com';
        $this->assertSame($url, Html::cleanParametersURL($url));

        $purl = $url . '?with=some&args=none';
        $this->assertSame($url, Html::cleanParametersURL($purl));
    }

    public function testIncludeHeaderTitleWithId(): void
    {
        $_GET['id'] = '2';
        $this->assertStringContainsString('<title>FAQ - 2 - GLPI</title>', Html::includeHeader('FAQ', display: false));

        $_GET['id'] = ['2'];
        $this->assertStringContainsString('<title>FAQ - GLPI</title>', Html::includeHeader('FAQ', display: false));
    }

    public function testDisplayMessageAfterRedirect()
    {
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [
            ERROR    => ['Something went really wrong :('],
            WARNING  => ['Oooops, I did it again!'],
        ];

        ob_start();
        Html::displayMessageAfterRedirect();
        $output = ob_get_clean();

        $this->assertMatchesRegularExpression(
            '/class="[^"]*bg-danger[^"]*".*Error.*Something went really wrong :\(/s',
            $output
        );

        $this->assertMatchesRegularExpression(
            '/class="[^"]*bg-warning[^"]*".*Warning.*Oooops, I did it again!/s',
            $output
        );

        $this->assertEmpty($_SESSION['MESSAGE_AFTER_REDIRECT']);
    }

    public function testDisplayBackLink()
    {
        global $CFG_GLPI;

        ob_start();
        Html::displayBackLink();
        $output = ob_get_clean();
        $this->assertSame('<a href="http://localhost">Back</a>', $output);

        $_SERVER['HTTP_REFERER'] = 'http://localhost/originalpage.html';
        ob_start();
        Html::displayBackLink();
        $output = ob_get_clean();
        $this->assertSame('<a href="http://localhost/originalpage.html">Back</a>', $output);
        $_SERVER['HTTP_REFERER'] = ''; // reset referer to prevent having this var in test loop mode
    }

    public function testAddConfirmationOnAction()
    {
        // Inline handlers are not generated when the CSP is enabled.
        $this->assertTrue(CspState::isEnabled());
        $this->assertSame('', @Html::addConfirmationOnAction('Are U\' OK?'));

        $this->disableCsp();

        $string = 'Are U\' OK?';
        $expected = 'onclick="if (window.confirm(&quot;Are U&amp;#039; OK?&quot;)){ ;return true;} else { return false;}"';
        $this->assertSame($expected, @Html::addConfirmationOnAction($string));

        $strings = ['Are you', 'OK?'];
        $expected = 'onclick="if (window.confirm(&quot;Are you\nOK?&quot;)){ ;return true;} else { return false;}"';
        $this->assertSame($expected, @Html::addConfirmationOnAction($strings));

        $actions = '$("#mydiv").focus();';
        $expected = 'onclick="if (window.confirm(&quot;Are U&amp;#039; OK?&quot;)){ $(&quot;#mydiv&quot;).focus();return true;} else { return false;}"';
        $this->assertSame($expected, @Html::addConfirmationOnAction($string, $actions));
    }

    public function testJsFunctions()
    {
        $this->assertSame("$('#myid')", @Html::jsGetElementbyID('myid'));
        $this->assertSame("$('#myid').trigger('setValue', 'myval');", @Html::jsSetDropdownValue('myid', 'myval'));
        $this->assertSame("$('#myid').val()", @Html::jsGetDropdownValue('myid'));
    }

    public function testCleanId()
    {
        $id = 'myid';
        $this->assertSame($id, Html::cleanId($id));

        $id = 'array[]';
        $expected = 'array__';
        $this->assertSame($expected, Html::cleanId($id));
    }

    public function testImage()
    {
        $path = '/path/to/image.png';
        $expected = '<img src="/path/to/image.png" title="" alt="" />';
        $this->assertSame($expected, Html::image($path));

        $options = [
            'title'  => 'My title',
            'alt'    => 'no img text',
        ];
        $expected = '<img src="/path/to/image.png" title="My title" alt="no img text" />';
        $this->assertSame($expected, Html::image($path, $options));

        $options = ['url' => 'mypage.php'];
        $expected = '<a href="mypage.php"><img src="/path/to/image.png" title="" alt="" class="pointer" /></a>';
        $this->assertSame($expected, Html::image($path, $options));

        $options = ['url' => 'mypage.php', 'class' => 'specific-class'];
        $expected = '<a href="mypage.php"><img src="/path/to/image.png" class="specific-class" title="" alt="" /></a>';
        $this->assertSame($expected, Html::image($path, $options));
    }

    public function testLink()
    {
        // Links are not generated anymore when the CSP is enabled, as they may contain inline handlers.
        $this->assertTrue(CspState::isEnabled());
        $this->assertSame('', @Html::link('My link', 'mylink.php'));

        $this->disableCsp();

        $text = 'My link';
        $url = 'mylink.php';

        $expected = '<a href="mylink.php" >My link</a>';
        $this->assertSame($expected, @Html::link($text, $url));

        $options = [
            'confirm'   => 'U sure?',
        ];
        $expected = '<a href="mylink.php" onclick="if (window.confirm(&quot;U sure?&quot;)){ ;return true;} else { return false;}">My link</a>';
        $this->assertSame($expected, @Html::link($text, $url, $options));

        $options['confirmaction'] = 'window.close();';
        $expected = '<a href="mylink.php" onclick="if (window.confirm(&quot;U sure?&quot;)){ window.close();return true;} else { return false;}">My link</a>';
        $this->assertSame($expected, @Html::link($text, $url, $options));
    }

    public function testHidden()
    {
        $name = 'hiddenfield';
        $expected = '<input type="hidden" name="hiddenfield"  />';
        $this->assertSame($expected, Html::hidden($name));

        $options = ['value'  => 'myval'];
        $expected = '<input type="hidden" name="hiddenfield" value="myval" />';
        $this->assertSame($expected, Html::hidden($name, $options));

        $options = [
            'value'  => [
                'a value',
                'another one',
            ],
        ];
        $expected = "<input type=\"hidden\" name=\"hiddenfield[0]\" value=\"a value\" />\n<input type=\"hidden\" name=\"hiddenfield[1]\" value=\"another one\" />\n";
        $this->assertSame($expected, Html::hidden($name, $options));

        $options = [
            'value'  => [
                'one' => 'a value',
                'two' => 'another one',
            ],
        ];
        $expected = "<input type=\"hidden\" name=\"hiddenfield[one]\" value=\"a value\" />\n<input type=\"hidden\" name=\"hiddenfield[two]\" value=\"another one\" />\n";
        $this->assertSame($expected, Html::hidden($name, $options));
    }

    public function testInput()
    {
        $name = 'in_put';
        $expected = '<input type="text" name="in_put" class="form-control" />';
        $this->assertSame($expected, Html::input($name));

        $options = [
            'value'     => 'myval',
            'class'     => 'a_class',
            'data-id'   => 12,
        ];
        $expected = '<input type="text" name="in_put" value="myval" class="a_class" data-id="12" />';
        $this->assertSame($expected, Html::input($name, $options));

        $options = [
            'type'      => 'number',
            'min'       => '10',
            'value'     => 'myval',
        ];
        $expected = '<input type="number" name="in_put" min="10" value="myval" class="form-control" />';
        $this->assertSame($expected, Html::input($name, $options));
    }

    public static function providerGetRefererUrl(): iterable
    {
        // Basic cases
        yield 'http://example.org/' => [
            'referer'  => 'http://example.org/',
            'expected' => 'http://example.org/',
        ];
        yield 'http://localhost/glpi/front/change.form.php?id=1' => [
            'referer'  => 'http://localhost/glpi/front/change.form.php?id=1',
            'expected' => 'http://localhost/glpi/front/change.form.php?id=1',
        ];

        // Invalid referer
        yield '/invalid/referer' => [
            'referer'  => '/invalid/referer',
            'expected' => null,
        ];
        yield '' => [
            'referer'  => '',
            'expected' => null,
        ];
    }

    #[DataProvider('providerGetRefererUrl')]
    public function testGetRefererUrl(string $referer, ?string $expected): void
    {
        $_SERVER['HTTP_REFERER'] = $referer;
        $this->assertSame($expected, Html::getRefererUrl());
    }

    public static function providerGetBackUrl(): iterable
    {
        // Basic cases
        yield 'http://localhost/glpi/front/change.form.php?id=1' => [
            'referer'  => 'http://localhost/glpi/front/change.form.php?id=1',
            'base_url' => 'http://localhost/glpi',
            'expected' => 'http://localhost/glpi/front/change.form.php?id=1',
        ];
        yield 'http://localhost/glpi/test.php?param1=1&param2=2&param3=3' => [
            'referer'  => 'http://localhost/glpi/test.php?param1=1&param2=2&param3=3',
            'base_url' => 'http://localhost/glpi',
            'expected' => 'http://localhost/glpi/test.php?param1=1&param2=2&param3=3',
        ];

        // `forcetab` param stripping
        yield 'http://localhost/glpi/front/change.form.php?id=1&forcetab=Change$2' => [
            'referer'  => 'http://localhost/glpi/front/change.form.php?id=1&forcetab=Change$2',
            'base_url' => 'http://localhost/glpi',
            'expected' => 'http://localhost/glpi/front/change.form.php?id=1',
        ];
        yield 'http://localhost/glpi/test.php?param1=1&param2=2&forcetab=test&param3=3' => [
            'referer'  => 'http://localhost/glpi/test.php?param1=1&param2=2&forcetab=test&param3=3',
            'base_url' => 'http://localhost/glpi',
            'expected' => 'http://localhost/glpi/test.php?param1=1&param2=2&param3=3',
        ];

        // Prevent switch between http and https schemes
        yield 'http://localhost/glpi/front/computer.form.php?id=1' => [
            'referer'  => 'http://localhost/glpi/front/computer.form.php?id=1',
            'base_url' => 'https://localhost/glpi',
            'expected' => 'http://localhost/glpi/front/computer.form.php?id=1',
        ];
        yield 'https://localhost/glpi/front/computer.form.php?id=1' => [
            'referer'  => 'https://localhost/glpi/front/computer.form.php?id=1',
            'base_url' => 'http://localhost/glpi',
            'expected' => 'https://localhost/glpi/front/computer.form.php?id=1',
        ];

        // Invalid referer
        yield '/invalid/referer' => [
            'referer'  => '/invalid/referer',
            'base_url' => 'http://localhost/glpi',
            'expected' => 'http://localhost/glpi',
        ];
        yield '' => [
            'referer'  => '',
            'base_url' => 'http://localhost/glpi',
            'expected' => 'http://localhost/glpi',
        ];
    }

    #[DataProvider('providerGetBackUrl')]
    public function testGetBackUrl(string $referer, string $base_url, string $expected): void
    {
        global $CFG_GLPI;

        $_SERVER['HTTP_REFERER'] = $referer;
        $CFG_GLPI['url_base'] = $base_url;

        $this->assertSame($expected, Html::getBackUrl());
    }

    public function testGetScssFileHash()
    {

        $structure = [
            'css' => [
                'all.scss' => <<<SCSS
body {
   font-size: 12px;
}
@import 'imports/borders';     /* import without extension */
@import 'imports/colors.scss'; /* import with extension */
SCSS,

                'another.scss' => <<<SCSS
form input {
   background: grey;
}
SCSS,

                'imports' => [
                    'borders.scss' => <<<SCSS
.big-border {
   border: 5px dashed black;
}
SCSS,
                    'colors.scss' => <<<SCSS
.red {
   color:red;
}
SCSS,
                ],
            ],
        ];
        vfsStream::setup('glpi', null, $structure);

        $files_md5 = [
            'all.scss'             => md5_file(vfsStream::url('glpi/css/all.scss')),
            'another.scss'         => md5_file(vfsStream::url('glpi/css/another.scss')),
            'imports/borders.scss' => md5_file(vfsStream::url('glpi/css/imports/borders.scss')),
            'imports/colors.scss'  => md5_file(vfsStream::url('glpi/css/imports/colors.scss')),
        ];

        // Composite scss file hash corresponds to self md5 suffixed by all imported scss md5
        $this->assertEquals(
            $files_md5['all.scss'] . $files_md5['imports/borders.scss'] . $files_md5['imports/colors.scss'],
            Html::getScssFileHash(vfsStream::url('glpi/css/all.scss'))
        );

        // Simple scss file hash corresponds to self md5
        $this->assertEquals(
            $files_md5['another.scss'],
            Html::getScssFileHash(vfsStream::url('glpi/css/another.scss'))
        );
    }

    public function testCompileScssForPlugin()
    {
        // FIXME remove the `@` operator once `scssphp/scssphp` and `league/uri` PHP 8.5 deprecation fixes will be released
        $compiled_scss = @Html::compileScss(['file' => '/plugins/tester/css/styles.scss']);

        // Strip comments to ease comparison.
        $compiled_scss = preg_replace('~/\*.*\*/~s', '', $compiled_scss);

        $this->assertEquals(
            <<<CSS
            
            nav > ul {
              margin: 0;
              padding: 0;
              list-style: none;
              color: blue;
            }
            CSS,
            $compiled_scss
        );
    }


    public static function getGenericDateTimeSearchItemsProvider(): array
    {
        return [
            [
                'options' => [
                    'with_time'          => true,
                    'with_future'        => false,
                    'with_days'          => false,
                    'with_specific_date' => false,
                ],
                'check_values' => [
                    'NOW'       => "Now",
                    '-4HOUR'    => "- 4 hours",
                    '-14MINUTE' => "- 14 minutes",
                ],
                'unwanted' => ['0', '4DAY', 'LASTMONDAY'],
            ],
            [
                'options' => [
                    'with_time'          => true,
                    'with_future'        => true,
                    'with_days'          => false,
                    'with_specific_date' => false,
                ],
                'check_values' => [
                    'NOW'       => "Now",
                    '-4HOUR'    => "- 4 hours",
                    '-14MINUTE' => "- 14 minutes",
                    '5DAY'      => "+ 5 days",
                    '11HOUR'    => "+ 11 hours",
                ],
                'unwanted' => ['0', 'LASTMONDAY'],
            ],
            [
                'options' => [
                    'with_time'          => false,
                    'with_future'        => true,
                    'with_days'          => false,
                    'with_specific_date' => false,
                ],
                'check_values' => [
                    'NOW'       => "Today",
                    '4DAY'      => "+ 4 days",
                    '-3DAY'      => "- 3 days",
                ],
                'unwanted' => ['0', 'LASTMONDAY', '-3MINUTE'],
            ],
            [
                'options' => [
                    'with_time'          => true,
                    'with_future'        => false,
                    'with_days'          => true,
                    'with_specific_date' => false,
                ],
                'check_values' => [
                    'NOW'        => "Now",
                    'TODAY'      => "Today",
                    '-4HOUR'     => "- 4 hours",
                    '-14MINUTE'  => "- 14 minutes",
                    'LASTMONDAY' => "last Monday",
                    'BEGINMONTH' => "Beginning of the month",
                    'BEGINYEAR'  => "Beginning of the year",
                ],
                'unwanted' => ['0', '+2DAY',],
            ],
            [
                'options' => [
                    'with_time'          => false,
                    'with_future'        => false,
                    'with_days'          => false,
                    'with_specific_date' => true,
                ],
                'check_values' => [
                    '0' => "Specify a date",
                ],
                'unwanted' => ['+2DAY', 'LASTMONDAY', '-3MINUTE'],
            ],
        ];
    }

    #[DataProvider('getGenericDateTimeSearchItemsProvider')]
    public function testGetGenericDateTimeSearchItems(
        array $options,
        array $check_values,
        array $unwanted
    ) {
        $values = Html::getGenericDateTimeSearchItems($options);

        foreach ($check_values as $key => $value) {
            $this->assertArrayHasKey($key, $values);
            $this->assertEquals($value, $values[$key]);
        }

        foreach ($unwanted as $key) {
            $this->assertArrayNotHasKey($key, $values);
        }
    }

    public function testShowGenericDateTimeSearchSpecificDateAlwaysSendsWithtimeFalse(): void
    {
        // Non-regression: with_time=true must NOT propagate to the specific date AJAX call.
        // Before the fix, withtime:true was sent, forcing a full H:i:S datetime picker.
        $output = Html::showGenericDateTimeSearch(
            'test_field',
            '2023-06-15',
            ['with_time' => true, 'with_specific_date' => true, 'display' => false]
        );

        $this->assertStringContainsString('withtime:false', $output);
        $this->assertStringNotContainsString('withtime:true', $output);
    }

    public function testShowGenericDateTimeSearchDefaultSpecificValueIsDateOnly(): void
    {
        // Non-regression: when the current value is not a specific date (e.g. 'NOW'),
        // specificvalue must default to Y-m-d (no time), so the time toggle starts unchecked.
        // Before the fix, the default was date("Y-m-d H:i:s"), which made the toggle default ON.
        $output = Html::showGenericDateTimeSearch(
            'test_field',
            'NOW',
            ['with_specific_date' => true, 'display' => false]
        );

        $this->assertMatchesRegularExpression('/specificvalue:"\d{4}-\d{2}-\d{2}"/', $output);
        $this->assertDoesNotMatchRegularExpression('/specificvalue:"\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}"/', $output);
    }

    public static function computeGenericDateTimeSearchProvider(): iterable
    {
        yield 'specific date only passes through' => [
            'val'          => '2023-06-15',
            'force_day'    => false,
            'specifictime' => mktime(14, 30, 0, 6, 15, 2023),
            'expected'     => '2023-06-15',
        ];
        yield 'specific datetime passes through' => [
            'val'          => '2023-06-15 10:30:00',
            'force_day'    => false,
            'specifictime' => mktime(14, 30, 0, 6, 15, 2023),
            'expected'     => '2023-06-15 10:30:00',
        ];
        yield 'NOW without force_day returns datetime' => [
            'val'          => 'NOW',
            'force_day'    => false,
            'specifictime' => mktime(14, 30, 0, 6, 15, 2023),
            'expected'     => '2023-06-15 14:30:00',
        ];
        yield 'NOW with force_day returns date only' => [
            'val'          => 'NOW',
            'force_day'    => true,
            'specifictime' => mktime(14, 30, 0, 6, 15, 2023),
            'expected'     => '2023-06-15',
        ];
        yield 'relative -1DAY' => [
            'val'          => '-1DAY',
            'force_day'    => false,
            'specifictime' => mktime(14, 30, 0, 6, 15, 2023),
            'expected'     => '2023-06-14 14:30:00',
        ];
        yield 'relative -2HOUR' => [
            'val'          => '-2HOUR',
            'force_day'    => false,
            'specifictime' => mktime(14, 30, 0, 6, 15, 2023),
            'expected'     => '2023-06-15 12:30:00',
        ];
        yield 'BEGINMONTH' => [
            'val'          => 'BEGINMONTH',
            'force_day'    => false,
            'specifictime' => mktime(14, 30, 0, 6, 15, 2023),
            'expected'     => '2023-06-01 00:00:00',
        ];
    }

    #[DataProvider('computeGenericDateTimeSearchProvider')]
    public function testComputeGenericDateTimeSearch(
        string $val,
        bool $force_day,
        int $specifictime,
        string $expected
    ): void {
        $this->assertEquals($expected, Html::computeGenericDateTimeSearch($val, $force_day, $specifictime));
    }

    public static function inputNameProvider(): iterable
    {
        yield [
            'name'      => 'itemtype',
            'expected'  => 'itemtype',
        ];

        yield [
            'name'      => 'link_abc1[itemtype]',
            'expected'  => 'link_abc1[itemtype]',
        ];

        yield [
            'name'      => 'foo\'"$**_23',
            'expected'  => 'foo__23',
        ];

        // Make sure the format used in form destination config is not broken
        yield [
            'name'     => 'config[glpi-form-destination-commonitilfield-olattrfield][slm_id]',
            'expected' => 'config[glpi-form-destination-commonitilfield-olattrfield][slm_id]',
        ];
    }

    #[DataProvider('inputNameProvider')]
    public function testSanitizeInputName(string $name, string $expected): void
    {
        $this->assertEquals($expected, Html::sanitizeInputName($name));
    }

    public static function domIdProvider(): iterable
    {
        yield [
            'name'      => 'itemtype',
            'expected'  => 'itemtype',
        ];

        yield [
            'name'      => 'foo\'"$**_23-1',
            'expected'  => 'foo__23-1',
        ];
    }

    #[DataProvider('domIdProvider')]
    public function testSanitizeDomId(string $name, string $expected): void
    {
        $this->assertEquals($expected, Html::sanitizeDomId($name));
    }

    public static function getMenuSectorForItemtypeProvider(): iterable
    {
        yield [
            'itemtype' => 'Computer',
            'expected' => 'assets',
        ];

        yield [
            'itemtype' => 'Ticket',
            'expected' => 'helpdesk',
        ];

        yield [
            'itemtype' => 'SoftwareLicense',
            'expected' => 'management',
        ];

        yield [
            'itemtype' => 'Project',
            'expected' => 'tools',
        ];

        yield [
            'itemtype' => 'User',
            'expected' => 'admin',
        ];

        yield [
            'itemtype' => 'Config',
            'expected' => 'config',
        ];

        yield [
            'itemtype' => MyPsr4Class::class,
            'expected' => 'management',
        ];
    }

    #[DataProvider('getMenuSectorForItemtypeProvider')]
    public function testGetMenuSectorForItemtype($itemtype, $expected): void
    {
        $this->assertEquals($expected, Html::getMenuSectorForItemtype($itemtype));
    }

    public static function timestampToRelativeStrProvider(): iterable
    {
        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => null,
            'expected'  => 'Never',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-01 00:00:00.000',
            'expected'  => 'Now',
        ];

        yield [
            'current' => '2025-01-01 12:00:00.000',
            'timestamp' => '2025-01-01 11:59:59.000',
            'expected'  => 'Just now',
        ];

        yield [
            'current' => '2025-01-01 12:00:00.000',
            'timestamp' => '2025-01-01 11:59:01.000',
            'expected'  => 'Just now',
        ];

        yield [
            'current' => '2025-01-01 12:00:00.000',
            'timestamp' => '2025-01-01 11:59:00.000',
            'expected'  => '1 minutes ago',
        ];

        yield [
            'current' => '2025-01-01 12:00:00.000',
            'timestamp' => '2025-01-01 11:00:01.000',
            'expected'  => '59 minutes ago',
        ];

        yield [
            'current' => '2025-01-01 23:59:59.000',
            'timestamp' => '2025-01-01 22:59:59.000',
            'expected'  => '1 hours ago',
        ];

        yield [
            'current' => '2025-01-01 23:59:59.000',
            'timestamp' => '2025-01-01 00:00:00.000',
            'expected'  => '23 hours ago',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2024-12-31 00:00:00.000',
            'expected'  => 'Yesterday',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2024-12-30 00:00:00.000',
            'expected'  => '2 days ago',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2024-12-19 00:00:00.000',
            'expected'  => '13 days ago',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2024-12-18 00:00:00.000',
            'expected'  => '2 weeks ago',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2024-12-02 00:00:00.000',
            'expected'  => '4 weeks ago',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2024-12-01 00:00:00.000',
            'expected'  => 'Last month',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2024-11-03 00:00:00.000',
            'expected'  => 'Last month',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2024-11-02 00:00:00.000',
            'expected'  => 'November 2024',
        ];

        yield [
            'current' => '2026-01-01 00:00:00.000',
            'timestamp' => '2024-12-31 00:00:00.000',
            'expected'  => 'December 2024',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-01 00:00:01.000',
            'expected'  => 'In a minute',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-01 00:01:59.000',
            'expected'  => 'In a minute',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-01 00:02:00.000',
            'expected'  => 'In 2 minutes',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-01 00:59:59.000',
            'expected'  => 'In 59 minutes',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-01 01:00:00.000',
            'expected'  => 'In an hour',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-01 01:59:59.000',
            'expected'  => 'In an hour',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-01 02:00:00.000',
            'expected'  => 'In 2 hours',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-01 23:59:59.000',
            'expected'  => 'In 23 hours',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-02 00:00:00.000',
            'expected'  => 'Tomorrow',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-02 23:59:59.000',
            'expected'  => 'Tomorrow',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-03 00:00:00.000',
            'expected'  => 'In 2 days',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-14 23:59:59.000',
            'expected'  => 'In 13 days',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-15 00:00:00.000',
            'expected'  => 'In 2 weeks',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-01-31 23:59:59.000',
            'expected'  => 'In 4 weeks',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-02-01 00:00:00.000',
            'expected'  => 'Next month',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-03-01 23:59:59.000',
            'expected'  => 'Next month',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-03-02 00:00:00.000',
            'expected'  => 'March 2025',
        ];

        yield [
            'current' => '2025-01-01 00:00:00.000',
            'timestamp' => '2025-12-31 00:00:00.000',
            'expected'  => 'December 2025',
        ];
    }

    #[DataProvider('timestampToRelativeStrProvider')]
    public function testTimestampToRelativeStr(string $current, ?string $timestamp, string $expected): void
    {
        $this->login();

        $_SESSION['glpi_currenttime'] = $current;
        $_SESSION['glpilanguage'] = 'en_GB';

        $this->assertSame($expected, Html::timestampToRelativeStr($timestamp));
    }

    public function testFileWithMissingTempFileDoesNotThrow(): void
    {
        $uploads = [
            '_filename'      => ['20230101_120000_0000000nonexistent.txt'],
            '_tag_filename'  => ['abc123tag'],
        ];

        $result = Html::file([
            'display' => false,
            'uploads' => $uploads,
        ]);

        $this->assertIsString($result);
        $this->hasPhpLogRecordThatContains('not found, skipping', LogLevel::WARNING);
    }

    public function testFileWithExistingTempFileReturnsFilename(): void
    {
        $filename = '20230101_120000_0000000testfile.txt';
        $filepath = GLPI_TMP_DIR . '/' . $filename;
        file_put_contents($filepath, 'test content');

        try {
            $uploads = [
                '_filename'      => [$filename],
                '_tag_filename'  => ['abc123tag'],
            ];

            $result = Html::file([
                'display' => false,
                'uploads' => $uploads,
            ]);

            $this->assertStringContainsString('testfile.txt', $result);
        } finally {
            unlink($filepath);
        }
    }

    public function testShowMassiveActionsSelectionTooLarge(): void
    {
        $this->login();
        $max_input_vars = Toolbox::get_max_input_vars();

        ob_start();
        Html::showMassiveActions([
            'num_displayed' => 10,
            'is_deleted' => 0,
            'container' => 'massformTicket318832853',
        ]);
        $output = ob_get_clean();

        $this->assertStringNotContainsString('Selection too large, massive action disabled.', $output);

        ob_start();
        Html::showMassiveActions([
            'num_displayed' => $max_input_vars + 1,
            'is_deleted' => 0,
            'container' => 'massformTicket318832853',
        ]);
        $output = ob_get_clean();

        $this->assertStringContainsString('Selection too large, massive action disabled.', $output);
    }

    public function testFileWithoutMultipleOptionDoesNotRenderMultipleAttribute(): void
    {
        $result = Html::file([
            'display' => false,
        ]);

        $this->assertStringNotContainsString("multiple='multiple'", $result);
    }

    public function testFileWithMultipleOptionRendersMultipleAttribute(): void
    {
        $result = Html::file([
            'display'  => false,
            'multiple' => true,
        ]);

        $this->assertStringContainsString("multiple='multiple'", $result);
    }

    public function testNotificationsAjaxOnlyStartedForAuthenticatedUsers(): void
    {
        global $CFG_GLPI, $FOOTER_LOADED;

        $CFG_GLPI['notifications_ajax'] = 1;

        $get_footers = static function () use (&$FOOTER_LOADED): array {
            $outputs = [];
            foreach (['footer', 'popFooter'] as $method) {
                $FOOTER_LOADED = false;
                ob_start();
                Html::$method();
                $outputs[$method] = ob_get_clean();
            }
            return $outputs;
        };

        // Anonymous visitors (e.g. on a public form) must not poll notifications,
        // the request would be rejected and their session destroyed.
        $this->logOut();
        $_SESSION['glpi_use_mode'] = \Session::NORMAL_MODE;
        foreach ($get_footers() as $output) {
            $this->assertStringNotContainsString('GLPINotificationsAjax', $output);
        }

        $this->login();
        foreach ($get_footers() as $output) {
            $this->assertStringContainsString('GLPINotificationsAjax', $output);
        }
    }

    public static function redirectProvider(): iterable
    {
        yield 'without _in_modal, URL without query string' => [
            'in_modal' => null,
            'dest'     => '/front/group.form.php',
            'expected' => '/front/group.form.php',
        ];
        yield 'without _in_modal, URL with query string' => [
            'in_modal' => null,
            'dest'     => '/front/group.form.php?id=1',
            'expected' => '/front/group.form.php?id=1',
        ];
        yield 'without _in_modal, URL with _in_modal already present' => [
            'in_modal' => null,
            'dest'     => '/front/group.form.php?id=1&_in_modal=1',
            'expected' => '/front/group.form.php?id=1&_in_modal=1',
        ];
        yield 'falsy _in_modal, URL without query string' => [
            'in_modal' => '0',
            'dest'     => '/front/group.form.php',
            'expected' => '/front/group.form.php',
        ];
        yield 'falsy _in_modal, URL with query string' => [
            'in_modal' => '0',
            'dest'     => '/front/group.form.php?id=1',
            'expected' => '/front/group.form.php?id=1',
        ];
        yield 'with _in_modal, URL without query string' => [
            'in_modal' => '1',
            'dest'     => '/front/group.form.php',
            'expected' => '/front/group.form.php?_in_modal=1',
        ];
        yield 'with _in_modal, URL with query string' => [
            'in_modal' => '1',
            'dest'     => '/front/group.form.php?id=1',
            'expected' => '/front/group.form.php?id=1&_in_modal=1',
        ];
        yield 'with _in_modal, URL with _in_modal as sole query param' => [
            'in_modal' => '1',
            'dest'     => '/front/group.form.php?_in_modal=1',
            'expected' => '/front/group.form.php?_in_modal=1',
        ];
        yield 'with _in_modal, URL with _in_modal already in query string' => [
            'in_modal' => '1',
            'dest'     => '/front/group.form.php?id=1&_in_modal=1',
            'expected' => '/front/group.form.php?id=1&_in_modal=1',
        ];
        yield 'without _in_modal, URL with fragment' => [
            'in_modal' => null,
            'dest'     => '/front/group.form.php?id=1#details',
            'expected' => '/front/group.form.php?id=1#details',
        ];
        yield 'with _in_modal, URL without query string and with fragment' => [
            'in_modal' => '1',
            'dest'     => '/front/group.form.php#details',
            'expected' => '/front/group.form.php?_in_modal=1#details',
        ];
        yield 'with _in_modal, URL with query string and fragment' => [
            'in_modal' => '1',
            'dest'     => '/front/group.form.php?id=1#details',
            'expected' => '/front/group.form.php?id=1&_in_modal=1#details',
        ];
        yield 'with _in_modal, URL with _in_modal and fragment' => [
            'in_modal' => '1',
            'dest'     => '/front/group.form.php?id=1&_in_modal=1#details',
            'expected' => '/front/group.form.php?id=1&_in_modal=1#details',
        ];
        yield 'with _in_modal, query-only URL' => [
            'in_modal' => '1',
            'dest'     => '?id=1',
            'expected' => '?id=1&_in_modal=1',
        ];
        yield 'with _in_modal, query-only URL with fragment' => [
            'in_modal' => '1',
            'dest'     => '?id=1#details',
            'expected' => '?id=1&_in_modal=1#details',
        ];
        yield 'with _in_modal, URL with similar query key not_in_modal' => [
            'in_modal' => '1',
            'dest'     => '/front/group.form.php?id=1&not_in_modal=1',
            'expected' => '/front/group.form.php?id=1&not_in_modal=1&_in_modal=1',
        ];
        yield 'with _in_modal, URL with explicit _in_modal=0' => [
            'in_modal' => '1',
            'dest'     => '/front/group.form.php?id=1&_in_modal=0',
            'expected' => '/front/group.form.php?id=1&_in_modal=0',
        ];
        yield 'with _in_modal, URL with _in_modal inside fragment only' => [
            'in_modal' => '1',
            'dest'     => '/front/group.form.php#section_in_modal=1',
            'expected' => '/front/group.form.php?_in_modal=1#section_in_modal=1',
        ];
        yield 'with _in_modal, external URL (SSO logout)' => [
            'in_modal' => '1',
            'dest'     => 'https://sso.example.com/logout',
            'expected' => 'https://sso.example.com/logout',
        ];
        yield 'with _in_modal, external URL with query string' => [
            'in_modal' => '1',
            'dest'     => 'https://sso.example.com/logout?next=1',
            'expected' => 'https://sso.example.com/logout?next=1',
        ];
        yield 'with _in_modal, protocol-relative external URL' => [
            'in_modal' => '1',
            'dest'     => '//sso.example.com/logout',
            'expected' => '//sso.example.com/logout',
        ];
        yield 'with _in_modal, same-host URL outside url_base' => [
            'in_modal' => '1',
            'dest'     => 'https://glpi.example.com/other-app/logout',
            'expected' => 'https://glpi.example.com/other-app/logout',
        ];
        yield 'with _in_modal, internal absolute URL matching url_base' => [
            'in_modal' => '1',
            'dest'     => 'https://glpi.example.com/glpi/front/group.form.php?id=1',
            'expected' => 'https://glpi.example.com/glpi/front/group.form.php?id=1&_in_modal=1',
        ];
        yield 'with _in_modal, internal absolute URL with uppercase host and default port' => [
            'in_modal' => '1',
            'dest'     => 'HTTPS://GLPI.EXAMPLE.COM:443/glpi/front/group.form.php?id=1',
            'expected' => 'HTTPS://GLPI.EXAMPLE.COM:443/glpi/front/group.form.php?id=1&_in_modal=1',
        ];
        yield 'with _in_modal, same host with non-default port' => [
            'in_modal' => '1',
            'dest'     => 'https://glpi.example.com:8443/glpi/front/group.form.php?id=1',
            'expected' => 'https://glpi.example.com:8443/glpi/front/group.form.php?id=1',
        ];
        yield 'with _in_modal, same host with different scheme' => [
            'in_modal' => '1',
            'dest'     => 'http://glpi.example.com/glpi/front/group.form.php?id=1',
            'expected' => 'http://glpi.example.com/glpi/front/group.form.php?id=1',
        ];
        yield 'with _in_modal, same host with sibling path prefix' => [
            'in_modal' => '1',
            'dest'     => 'https://glpi.example.com/glpi2/front/group.form.php?id=1',
            'expected' => 'https://glpi.example.com/glpi2/front/group.form.php?id=1',
        ];
        yield 'with _in_modal, same host with different case in base path' => [
            'in_modal' => '1',
            'dest'     => 'https://glpi.example.com/GLPI/front/group.form.php?id=1',
            'expected' => 'https://glpi.example.com/GLPI/front/group.form.php?id=1',
        ];
        $large_query = implode('&', array_map(static fn(int $i): string => "p{$i}={$i}", range(1, 1005)));
        yield 'with _in_modal, large query (>1000 params) already containing _in_modal' => [
            'in_modal' => '1',
            'dest'     => "/front/group.form.php?{$large_query}&_in_modal=1",
            'expected' => "/front/group.form.php?{$large_query}&_in_modal=1",
        ];
    }

    #[DataProvider('redirectProvider')]
    public function testRedirect(?string $in_modal, string $dest, string $expected): void
    {
        global $CFG_GLPI;

        $previous_request = $_REQUEST;
        $had_url_base = array_key_exists('url_base', $CFG_GLPI);
        $previous_url_base = $CFG_GLPI['url_base'] ?? null;
        $CFG_GLPI['url_base'] = 'https://glpi.example.com/glpi';
        if ($in_modal === null) {
            unset($_REQUEST['_in_modal']);
        } else {
            $_REQUEST['_in_modal'] = $in_modal;
        }

        try {
            Html::redirect($dest);
        } catch (RedirectException $e) {
            $this->assertSame($expected, $e->getResponse()->getTargetUrl());
            $this->assertSame(302, $e->getResponse()->getStatusCode());
        } finally {
            $_REQUEST = $previous_request;
            if ($had_url_base) {
                $CFG_GLPI['url_base'] = $previous_url_base;
            } else {
                unset($CFG_GLPI['url_base']);
            }
        }
    }
}
