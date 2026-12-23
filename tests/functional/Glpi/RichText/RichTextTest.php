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

namespace tests\units\Glpi\RichText;

use Document;
use Document_Item;
use Glpi\Form\Tag\AnswerTagProvider;
use Glpi\Form\Tag\Tag;
use Glpi\RichText\RichText;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Rule;
use Ticket;

use function Safe\file_get_contents;
use function Safe\file_put_contents;

class RichTextTest extends DbTestCase
{
    public static function getSafeHtmlProvider(): iterable
    {
        // Native PHP parser is used in PHP 8.4+, and results slightly differ
        if (\PHP_VERSION_ID < 80400) {
            $pre_content_separator = "\n";
            $tbody_opening_tag = "";
            $tbody_closing_tag = "";
        } else {
            $pre_content_separator = "";
            $tbody_opening_tag = "<tbody>";
            $tbody_closing_tag = "</tbody>";
        }

        // Empty content would not be altered
        yield [
            'content'                => null,
            'encode_output_entities' => false,
            'expected_result'        => '',
        ];
        yield [
            'content'                => '',
            'encode_output_entities' => false,
            'expected_result'        => '',
        ];

        // Handling of encoded result (to be used in textarea for instance)
        yield [
            'content'                => '<p>Some HTML content with special chars like &gt; &amp; &lt;.</p>',
            'encode_output_entities' => true,
            'expected_result'        => '&lt;p&gt;Some HTML content with special chars like &amp;gt; &amp;amp; &amp;lt;.&lt;/p&gt;',
        ];

        // Handling of special chars (<, > and &)
        $xml_sample = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<root>
  <desc><![CDATA[Some CDATA content]]></desc>
  <url>http://www.glpi-project.org/void?test=1&amp;debug=1</url>
</root>
XML;
        $content = '<h1>XML example</h1>' . "\n" . htmlspecialchars($xml_sample);
        $result  = '<h1>XML example</h1>' . "\n" . str_replace(['&', '<', '>', '"', '='], ['&amp;', '&lt;', '&gt;', '&#34;', '&#61;'], $xml_sample);
        yield [
            'content'                => $content,
            'encode_output_entities' => false,
            'expected_result'        => $result,
        ];

        // Handling of plain-text transformation
        yield [
            'content'                => <<<PLAINTEXT
Plain text content created by mailcollector.

1. br should be added for each "\\r?\\n"

2. contained URL are no longer transformed into links:
 - www.glpi-project.org
 - mailto:test@glpi-project.org

PLAINTEXT,
            'encode_output_entities' => false,
            'expected_result'        => <<<HTML
<p>Plain text content created by mailcollector.<br />
<br />
1. br should be added for each &#34;\\r?\\n&#34;<br />
<br />
2. contained URL are no longer transformed into links:<br />
 - www.glpi-project.org<br />
 - mailto:test&#64;glpi-project.org<br />
</p>
HTML,
        ];

        // Misplaced table content is wrapped in a cell, to prevent browsers from closing the parent table early
        /*
         * @TODO Fix expected result depending on PHP version.
         *
        yield [
            'content'                => '<table><tr><td>a</td></tr><table><tr><td>b</td></tr></table></td></tr></table>'
                . '<table><tbody><tr><div>c</div></tr></tbody></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table>' . $tbody_opening_tag . '<tr><td>a</td></tr><tr><td><table>' . $tbody_opening_tag . '<tr><td>b</td></tr>' . $tbody_closing_tag . '</table></td></tr>' . $tbody_closing_tag . '</table>'
                . '<table><tbody><tr><td><div>c</div></td></tr></tbody></table>',
        ];
        */

        // Cells outside a row are moved into a row, without being nested in another cell
        yield [
            'content'                => '<table><td>a</td><td>b</td></table><table><tbody><th>c</th></tbody></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table>' . $tbody_opening_tag . '<tr><td>a</td><td>b</td></tr>' . $tbody_closing_tag . '</table><table><tbody><tr><th>c</th></tr></tbody></table>',
        ];

        // Content of a column group that follows its columns is moved after it, as browsers do
        /*
         * @TODO Fix expected result depending on PHP version.
         *
        yield [
            'content'                => '<table><colgroup><col><table><tr><td>a</td></tr></table></colgroup><tr><td>b</td></tr></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table><colgroup><col /></colgroup>' . $tbody_opening_tag . '<tr><td><table>' . $tbody_opening_tag . '<tr><td>a</td></tr>' . $tbody_closing_tag . '</table></td></tr><tr><td>b</td></tr>' . $tbody_closing_tag . '</table>',
        ];
        */
        yield [
            'content'                => '<table><colgroup><col><tbody><tr><td>a</td><td>b</td></tr></tbody></table>'
                . '<table><colgroup><col><tr><td>c</td></tr></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table><colgroup><col /></colgroup><tbody><tr><td>a</td><td>b</td></tr></tbody></table>'
                . '<table><colgroup><col /></colgroup>' . $tbody_opening_tag . '<tr><td>c</td></tr>' . $tbody_closing_tag . '</table>',
        ];

        // Scripts, styles and form feeds between columns do not close the column group
        /*
         * @TODO Fix expected result depending on PHP version.
         *
        yield [
            'content'                => "<table><colgroup><col><script>x()</script><col>\f<col></colgroup><tr><td>a</td></tr></table>",
            'encode_output_entities' => false,
            'expected_result'        => "<table><colgroup><col /><col />\f<col /></colgroup>' . $tbody_opening_tag . '<tr><td>a</td></tr>' . $tbody_closing_tag . '</table>",
        ];
        */

        // Scripts and styles between cells outside a row do not split the implicit row
        yield [
            'content'                => '<table><td>a</td><script>x()</script><td>b</td></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table>' . $tbody_opening_tag . '<tr><td>a</td><td>b</td></tr>' . $tbody_closing_tag . '</table>',
        ];

        // Table elements outside a table are removed, but their content is kept
        yield [
            'content'                => '<div><td>a</td></div><p><caption>b</caption></p><span><th>c</th></span>'
                . '<tr><table><tr><td>d</td></tr></table></tr>',
            'encode_output_entities' => false,
            'expected_result'        => '<div>a</div><p>b</p><span>c</span><table>' . $tbody_opening_tag . '<tr><td>d</td></tr>' . $tbody_closing_tag . '</table>',
        ];

        // Table elements that are not in their expected parent inside a table are removed too
        /*
         * @TODO Fix expected result depending on PHP version.
         *
        yield [
            'content'                => '<table><tr><td><div><td>a</td></div><table><tr><td>b</td></tr></table></td></tr></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table>' . $tbody_opening_tag . '<tr><td><div>a</div><table>' . $tbody_opening_tag . '<tr><td>b</td></tr>' . $tbody_closing_tag . '</table></td></tr>' . $tbody_closing_tag . '</table>',
        ];
        */

        // Scripts and styles inside a table are dropped without leaving an empty row
        yield [
            'content'                => '<table><tr><td>a</td></tr><style>p{}</style><tr><script>x()</script><td>b</td></tr></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table>' . $tbody_opening_tag . '<tr><td>a</td></tr><tr><td>b</td></tr>' . $tbody_closing_tag . '</table>',
        ];

        // Elements dropped by the sanitizer inside a table do not leave an empty cell or row
        yield [
            'content'                => '<table><tr><td>a</td></tr><iframe src="x"></iframe><tr><td>b</td><form><input></form><td>c</td></tr></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table>' . $tbody_opening_tag . '<tr><td>a</td></tr><tr><td>b</td><td>c</td></tr>' . $tbody_closing_tag . '</table>',
        ];

        // Cleaning of HTML structure
        yield [
            'content'                => <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>This title should be stripped</title>
</head>
<body>
  <h1>Test</h1>
  
  <style>
    body {
      color: red;
    }
  </style>
  
  <p>Hello world!</p>
  <script>$(function(){ dosomething(); });</script>
</body>
HTML,
            'encode_output_entities' => false,
            'expected_result'        => <<<HTML
  <h1>Test</h1>
  
  <p>Hello world!</p>
HTML,
        ];

        // Unauthorized elements should be cleaned, other should be preserved
        yield [
            'content'                => <<<HTML
<h1>Form element should be removed</h1>
<form action="http://malicious/phishing.php">
  <div>
    <label>e-mail:</label><input type="email" /><br />
    <label>password:</label><input type="password" />
    <input type="hidden" name="test3" value="malicious-input" />
    <button type="submit">OK</button>
    <select name="test1">
        <option value="1">Opt 1</option>
        <option value="2">Opt 2</option>
    </select>
    <textarea name="test2">Some textarea content</textarea>
  </div>
</form>

<h1>Only allowed schemes should be allowed in links</h1>
<p>
  <a href="/test-1">test relative link</a>
  <a href="http://domain.tld/test-2">test HTTP</a>
  <a href="https://domain.tld/test-3">test HTTPS</a>
  <a href="ftp://intranet/path/to/ftp-dir">test FTP</a>
  <a href="notes://notes.local/path/to/document">test Notes</a>

  <a href="hack://powned.domain/phishing">invalid link</a>
</p>

<h1>on* attributes should be removed</h1>
<p>
  <a onclick="steal_cookies()" href="/test">test</a>
  <img onload="steal_cookies()" src="logo.png" alt="test image 1" />
  <img onerror="steal_cookies()" src="/does/not/exists.jpg" alt="test image 2" />
</p>

<h1>Iframes should be removed (by default)</h1>
<iframe src="/path/to/iframe"></iframe>

<h1>Applets, embed and objects should be removed</h1>
<applet code="Main.class"></applet>
<embed src="test.swf" type="application/x-shockwave-flash"></embed>
<object classid="clsid:CAFEEFAC-0015-0000-0000-ABCDEFFEDCBA"><param name="code" value="Main.class"></object>

<h1>Comments and CDATA should be removed</h1>
<p>
  <!-- This is an HTML comment -->
  Legit text
  <![CDATA[Some CDATA]]>
</p>
<P>Uppercase tag will be normalized to lowercase tag</P>

<h1>Legit elements should be preserved</h1>
<h2>All</h2>
<h3>titles</h3>
<h4>levels</h4>
<h5>are</h5>
<h6>allowed</h6>
<p>paragraphs are allowed</p>
<p>
  Legitimate links href are OK:
  <a href="/test">http link</a>,
  <a href="mailto:test@glpi-project.org">mailto link</a>,
  ...
</p>
<ul>
  <li>
    <ul>
      <li>
        <ol>
          <li>Nested</li>
          <li>lists</li>
          <li>are</li>
          <li>allowed</li>
        </ol>
      </li>
    </ul>
  </li>
</ul>
<p>
  img, audio and video are allowed
  <img src="/path/to/img.jpg" alt="img" />
  <img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAgAAAAIAQMAAAD+wSzIAAAABlBMVEX///+/v7+jQ3Y5AAAADklEQVQI12P4AIX8EAgALgAD/aNpbtEAAAAASUVORK5CYII" alt="b64 img" />
  <audio src="/path/to/audio.mp3"></audio>
  <video><source src="/path/to/video.mp4" type="video/mp4" /></video>
</p>
<div>
  blockquote and pre are preserved
  <blockquote>
    <p>
      Bla bla<br />
      bla bla
    </p>
  </blockquote>
  <pre>
  public function () {
    alert('Hello world!');
  }
  </pre>
</div>
HTML,
            'encode_output_entities' => false,
            'expected_result'        => <<<HTML
<h1>Form element should be removed</h1>

  <div>
    <label>e-mail:</label><br />
    <label>password:</label>
    
    OK
    
        Opt 1
        Opt 2
    
    Some textarea content
  </div>


<h1>Only allowed schemes should be allowed in links</h1>
<p>
  <a href="/test-1">test relative link</a>
  <a href="http://domain.tld/test-2">test HTTP</a>
  <a href="https://domain.tld/test-3">test HTTPS</a>
  <a href="ftp://intranet/path/to/ftp-dir">test FTP</a>
  <a href="notes://notes.local/path/to/document">test Notes</a>

  <a>invalid link</a>
</p>

<h1>on* attributes should be removed</h1>
<p>
  <a href="/test">test</a>
  <img src="logo.png" alt="test image 1" />
  <img src="/does/not/exists.jpg" alt="test image 2" />
</p>

<h1>Iframes should be removed (by default)</h1>


<h1>Applets, embed and objects should be removed</h1>




<h1>Comments and CDATA should be removed</h1>
<p>
  
  Legit text
  
</p>
<p>Uppercase tag will be normalized to lowercase tag</p>

<h1>Legit elements should be preserved</h1>
<h2>All</h2>
<h3>titles</h3>
<h4>levels</h4>
<h5>are</h5>
<h6>allowed</h6>
<p>paragraphs are allowed</p>
<p>
  Legitimate links href are OK:
  <a href="/test">http link</a>,
  <a href="mailto:test&#64;glpi-project.org">mailto link</a>,
  ...
</p>
<ul>
  <li>
    <ul>
      <li>
        <ol>
          <li>Nested</li>
          <li>lists</li>
          <li>are</li>
          <li>allowed</li>
        </ol>
      </li>
    </ul>
  </li>
</ul>
<p>
  img, audio and video are allowed
  <img src="/path/to/img.jpg" alt="img" />
  <img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAgAAAAIAQMAAAD&#43;wSzIAAAABlBMVEX///&#43;/v7&#43;jQ3Y5AAAADklEQVQI12P4AIX8EAgALgAD/aNpbtEAAAAASUVORK5CYII" alt="b64 img" />
  <audio src="/path/to/audio.mp3"></audio>
  <video><source src="/path/to/video.mp4" type="video/mp4" /></video>
</p>
<div>
  blockquote and pre are preserved
  <blockquote>
    <p>
      Bla bla<br />
      bla bla
    </p>
  </blockquote>
  <pre>$pre_content_separator  public function () {
    alert(&#039;Hello world!&#039;);
  }
  </pre>
</div>
HTML,
        ];

        // TinyMCE (Ephox) editor artifacts should be stripped
        // e.g. drag-and-drop overlay blocker that gets saved into content and renders as a full-screen overlay
        yield 'TinyMCE ephox editor artifacts should be removed' => [
            'content'                => <<<HTML
<p>Some content</p>
<div class="ephox-dragster-blocker" style="position: fixed; left: 0px; top: 0px; width: 100%; height: 100%;" role="presentation"> </div>
HTML,
            'encode_output_entities' => false,
            'expected_result'        => '<p>Some content</p>',
        ];
        yield 'TinyMCE ephox blocker containing a non-breaking space entity should be removed' => [
            'content'                => <<<HTML
<p>Some content</p>
<div class="ephox-dragster-blocker" style="position: fixed; left: 0px; top: 0px; width: 100%; height: 100%;" role="presentation">&nbsp;</div>
HTML,
            'encode_output_entities' => false,
            'expected_result'        => '<p>Some content</p>',
        ];
        yield 'TinyMCE ephox blocker containing a non-breaking space should be removed' => [
            'content'                => "<p>Some content</p>\n<div class=\"ephox-dragster-blocker\" role=\"presentation\">\u{00A0}</div>",
            'encode_output_entities' => false,
            'expected_result'        => '<p>Some content</p>',
        ];

        // Deprecated html attributes should not be transformed into styles
        // see #11580
        yield [
            'content'                => '<table height=100 width=0 align="left" cellspacing=10 style="width: 100%;"><tr><td>Test</td></tr></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table height="100" width="0" align="left" cellspacing="10" style="width: 100%;">' . $tbody_opening_tag . '<tr><td>Test</td></tr>' . $tbody_closing_tag . '</table>',
        ];

        yield 'User mention tag must be preserved' => [
            'content' => <<<HTML
<p>
  Hi <span contenteditable="false" data-user-mention="true" data-user-id="2">@glpi</span>&nbsp;
  ...
</p>
HTML,
            'encode_output_entities' => false,
            'expected_result' => <<<HTML
<p>
  Hi <span contenteditable="false" data-user-mention="true" data-user-id="2">&#64;glpi</span> 
  ...
</p>
HTML,
        ];
        yield 'Do not remove content editable on span' => [
            'content' => '<span contenteditable="true">Editable content</span>',
            'encode_output_entities' => false,
            'expected_result' => '<span contenteditable="true">Editable content</span>',
        ];

        $tag = new Tag(
            label: __("My label"),
            value: 5, // Fake id
            provider: new AnswerTagProvider(),
        );
        yield 'Html content of form tags should not be modified' => [
            'content' => $tag->html,
            'encode_output_entities' => false,
            'expected_result' => $tag->html,
        ];

        yield '`class` attributes should be preserved' => [
            'content'                => '<p class="myclass">Test</p><div class="alert">/!\ Warning !</div>',
            'encode_output_entities' => false,
            'expected_result'        => '<p class="myclass">Test</p><div class="alert">/!\ Warning !</div>',
        ];

        // Table border attribute should be preserved (fix #21489)
        yield '`border` attribute on table should be preserved' => [
            'content'                => '<table border="1"><tr><td>Cell content</td></tr></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table border="1">' . $tbody_opening_tag . '<tr><td>Cell content</td></tr>' . $tbody_closing_tag . '</table>',
        ];

        yield '`bgcolor` attribute on table elements should be preserved' => [
            'content'                => '<table bgcolor="#f0f0f0"><tr bgcolor="#ffffff"><th bgcolor="#cccccc">Header</th><td bgcolor="#eeeeee">Data</td></tr></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table bgcolor="#f0f0f0">' . $tbody_opening_tag . '<tr bgcolor="#ffffff"><th bgcolor="#cccccc">Header</th><td bgcolor="#eeeeee">Data</td></tr>' . $tbody_closing_tag . '</table>',
        ];

        yield 'table with both `border` and `bgcolor` attributes' => [
            'content'                => '<table border="1" bgcolor="#ffffff"><tr><td>Test</td></tr></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table border="1" bgcolor="#ffffff">' . $tbody_opening_tag . '<tr><td>Test</td></tr>' . $tbody_closing_tag . '</table>',
        ];

        yield '`border` attribute should be removed from non-table elements' => [
            'content'                => '<div border="1">This is a div</div><p border="1">This is a paragraph</p>',
            'encode_output_entities' => false,
            'expected_result'        => '<div>This is a div</div><p>This is a paragraph</p>',
        ];

        yield 'complex table with multiple presentation attributes (fix #21489)' => [
            'content'                => '<table border="1" cellspacing="0" cellpadding="5" bgcolor="#f5f5f5"><thead><tr bgcolor="#cccccc"><th>Column 1</th><th>Column 2</th></tr></thead><tbody><tr><td bgcolor="#ffffff">Data 1</td><td>Data 2</td></tr></tbody></table>',
            'encode_output_entities' => false,
            'expected_result'        => '<table border="1" cellspacing="0" cellpadding="5" bgcolor="#f5f5f5"><thead><tr bgcolor="#cccccc"><th>Column 1</th><th>Column 2</th></tr></thead><tbody><tr><td bgcolor="#ffffff">Data 1</td><td>Data 2</td></tr></tbody></table>',
        ];

        yield [
            'content'                => '<a href="mailto:?subject=[GLPI #1234]&amp;cc=glpi@test.fr">[GLPI #1234]</a>',
            'encode_output_entities' => false,
            'expected_result'        => '<a href="mailto:?subject&#61;[GLPI%20#1234]&amp;cc&#61;glpi&#64;test.fr">[GLPI #1234]</a>',
        ];

        yield [
            'content'                => '<span contenteditable="false" data-user-mention="true" data-user-id="5">@normal</span>',
            'encode_output_entities' => false,
            'expected_result'        => '<span contenteditable="false" data-user-mention="true" data-user-id="5">&#64;normal</span>',
        ];

        global $CFG_GLPI;
        yield [
            'content'                => '<a class="user-mention" href="' . $CFG_GLPI['root_doc'] . '/front/user.form.php?id=5">@normal</a>',
            'encode_output_entities' => false,
            'expected_result'        => '<a class="user-mention" href="' . $CFG_GLPI['root_doc'] . '/front/user.form.php?id&#61;5">&#64;normal</a>',
        ];

        // Video embed placeholder attributes are inert and preserved in every context.
        // getSafeHtml never materializes them into an iframe — that is done downstream
        // by VideoEmbedRenderer — so keeping them everywhere is safe.
        yield 'data-video-* placeholder attributes are preserved' => [
            'content'                => '<p>Watch this:</p><div class="video-embed" data-video-provider="youtube" data-video-id="dQw4w9WgXcQ"></div>',
            'encode_output_entities' => false,
            'expected_result'        => '<p>Watch this:</p><div class="video-embed" data-video-provider="youtube" data-video-id="dQw4w9WgXcQ"></div>',
        ];
        yield 'data-video-src placeholder attribute is preserved' => [
            'content'                => '<p>Watch this:</p><div class="video-embed" data-video-provider="video" data-video-src="https://cdn.example.com/clip.mp4"></div>',
            'encode_output_entities' => false,
            'expected_result'        => '<p>Watch this:</p><div class="video-embed" data-video-provider="video" data-video-src="https://cdn.example.com/clip.mp4"></div>',
        ];
    }

    #[DataProvider('getSafeHtmlProvider')]
    public function testGetSafeHtml(
        ?string $content,
        bool $encode_output_entities,
        string $expected_result
    ) {
        $richtext = new RichText();

        $this->assertEquals(
            $expected_result,
            $richtext->getSafeHtml($content, $encode_output_entities)
        );
    }

    public function testGetSafeHtmlDoChangeDocPath()
    {
        global $CFG_GLPI;

        // Images path should be corrected when root doc changed
        // see #15113

        $richtext = new RichText();

        foreach (['', '/glpi', '/path/to/glpi'] as $expected_prefix) {
            $CFG_GLPI['root_doc'] = $expected_prefix;
            foreach (['/previous/glpi/path', '', '/glpi'] as $previous_prefix) {
                $content = <<<HTML
    <p>
      Images path should be corrected when root doc changed:
      <a href="{$previous_prefix}/front/document.send.php?docid=180&amp;itemtype=Ticket&amp;items_id=515" target="_blank">
        <img src="{$previous_prefix}/front/document.send.php?docid=180&amp;itemtype=Ticket&amp;items_id=515" alt="34c09468-b2d8e96f-64f991f5ce1660.58639912" width="248">
      </a>
    </p>
HTML;
                $encode_output_entities = false;
                $expected_result = <<<HTML
    <p>
      Images path should be corrected when root doc changed:
      <a href="{$expected_prefix}/front/document.send.php?docid&#61;180&amp;itemtype&#61;Ticket&amp;items_id&#61;515" target="_blank">
        <img src="{$expected_prefix}/front/document.send.php?docid&#61;180&amp;itemtype&#61;Ticket&amp;items_id&#61;515" alt="34c09468-b2d8e96f-64f991f5ce1660.58639912" width="248" />
      </a>
    </p>
HTML;
                $this->assertEquals(
                    $expected_result,
                    $richtext->getSafeHtml($content, $encode_output_entities)
                );
            }
        }
    }

    public static function getTextFromHtmlProvider(): iterable
    {
        global $CFG_GLPI;

        // Handling of basic content
        yield [
            'content'                => '<p>Some HTML text</p>',
            'keep_presentation'      => false,
            'compact'                => false,
            'encode_output_entities' => false,
            'preserve_case'          => false,
            'preserve_line_breaks'   => false,
            'expected_result'        => 'Some HTML text',
        ];

        // Handling of encoded result (to be used in textarea for instance)
        yield [
            'content'                => '<p>Some HTML content with special chars like &gt; &amp; &lt;.</p>',
            'keep_presentation'      => false,
            'compact'                => false,
            'encode_output_entities' => true,
            'preserve_case'          => false,
            'preserve_line_breaks'   => false,
            'expected_result'        => 'Some HTML content with special chars like &gt; &amp; &lt;.',
        ];

        // Handling of special chars (<, > and &)
        $xml_sample = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<root>
  <desc><![CDATA[Some CDATA content]]></desc>
  <url>http://www.glpi-project.org/void?test=1&amp;debug=1</url>
</root>
XML;
        $content = '<h1>XML example</h1>' . "\n" . htmlspecialchars($xml_sample);
        $result  = <<<PLAINTEXT
XML example <?xml version="1.0" encoding="UTF-8"?> <root> <desc><![CDATA[Some CDATA content]]></desc> <url>http://www.glpi-project.org/void?test=1&amp;debug=1</url> </root>
PLAINTEXT;
        yield [
            'content'                => $content,
            'keep_presentation'      => false,
            'compact'                => false,
            'encode_output_entities' => false,
            'preserve_case'          => false,
            'preserve_line_breaks'   => false,
            'expected_result'        => $result,
        ];

        // Simple text without presentation from complex HTML
        $content = <<<HTML
<h1>A title</h1>
<p>Text in a paragraph</p>
<ul>
  <li>el 1</li>
  <li>el 2</li>
</ul>
<div>
  <a href="/front/computer.form.php?id=150"><img src="/path/to/img" alt="an image" /></a>
  Should I yell <strong>for the important words</strong>?
</div>
HTML;
        yield [
            'content'                => $content,
            'keep_presentation'      => false,
            'compact'                => false,
            'encode_output_entities' => false,
            'preserve_case'          => false,
            'preserve_line_breaks'   => false,
            'expected_result'        => 'A title Text in a paragraph el 1 el 2 Should I yell for the important words?',
        ];
        yield [
            'content'                => $content,
            'keep_presentation'      => false,
            'compact'                => false,
            'encode_output_entities' => false,
            'preserve_case'          => false,
            'preserve_line_breaks'   => true,
            'expected_result'        => <<<PLAINTEXT
A title
Text in a paragraph

el 1
el 2

Should I yell for the important words?
PLAINTEXT,
        ];

        // Text with presentation from complex HTML
        yield [
            'content'                => $content,
            'keep_presentation'      => true,
            'compact'                => false,
            'encode_output_entities' => false,
            'preserve_case'          => false,
            'preserve_line_breaks'   => false,
            'expected_result'        => <<<PLAINTEXT
A TITLE

Text in a paragraph

 	* el 1
 	* el 2

 [an image] [{$CFG_GLPI['url_base']}/front/computer.form.php?id=150] Should I yell FOR THE IMPORTANT WORDS? 
PLAINTEXT,
        ];

        // Text with presentation from complex HTML (compact mode)
        yield [
            'content'                => $content,
            'keep_presentation'      => true,
            'compact'                => true,
            'encode_output_entities' => false,
            'preserve_case'          => false,
            'preserve_line_breaks'   => false,
            'expected_result'        => <<<PLAINTEXT
A TITLE

Text in a paragraph

 	* el 1
 	* el 2

 [an image] Should I yell FOR THE IMPORTANT WORDS? 
PLAINTEXT,
        ];

        // Text with presentation from complex HTML (with no case transformation)
        yield [
            'content'                => $content,
            'keep_presentation'      => true,
            'compact'                => true,
            'encode_output_entities' => false,
            'preserve_case'          => true,
            'preserve_line_breaks'   => false,
            'expected_result'        => <<<PLAINTEXT
A title

Text in a paragraph

 	* el 1
 	* el 2

 [an image] Should I yell for the important words? 
PLAINTEXT,
        ];

        // Video embed placeholders are replaced by their watch URL in plaintext
        yield 'Video embed placeholder substituted in plaintext output' => [
            'content'                => '<p>Watch:</p><div data-video-provider="youtube" data-video-id="dQw4w9WgXcQ"></div>',
            'keep_presentation'      => false,
            'compact'                => false,
            'encode_output_entities' => false,
            'preserve_case'          => true,
            'preserve_line_breaks'   => false,
            'expected_result'        => 'Watch:[YouTube: https://www.youtube.com/watch?v=dQw4w9WgXcQ]',
        ];
    }

    #[DataProvider('getTextFromHtmlProvider')]
    public function testGetTextFromHtml(
        string $content,
        bool $keep_presentation,
        bool $compact,
        bool $encode_output_entities,
        bool $preserve_case,
        bool $preserve_line_breaks,
        string $expected_result
    ) {
        $richtext = new RichText();

        $this->assertEquals(
            $expected_result,
            $richtext->getTextFromHtml(
                $content,
                $keep_presentation,
                $compact,
                $encode_output_entities,
                $preserve_case,
                $preserve_line_breaks
            )
        );
    }

    public static function isRichTextHtmlContentProvider(): iterable
    {
        yield [
            'content'                => <<<PLAINTEXT
This is a plain text content.
It should not be considered as HTML, although it contains < and > chars.
PLAINTEXT,
            'expected_result'        => false,
        ];

        yield [
            'content'                => <<<HTML
<a href="/">GLPI</a>
HTML,
            'expected_result'        => true,
        ];

        yield [
            'content'                => <<<HTML
<p>Some HTML text</p>
HTML,
            'expected_result'        => true,
        ];

        yield [
            'content'                => <<<HTML
<DIV>Uppercase HTML tag</DIV>
HTML,
            'expected_result'        => true,
        ];
    }

    #[DataProvider('isRichTextHtmlContentProvider')]
    public function testIsRichTextHtmlContent(string $content, bool $expected_result)
    {
        $richtext = new RichText();

        $this->assertSame($expected_result, $richtext->isRichTextHtmlContent($content));
    }


    public static function getEnhancedHtmlProvider(): iterable
    {
        yield [
            'content'                => '<p>Some text without images.</p>',
            'expected_result'        => '<p>Some text without images.</p>',
        ];

        yield [
            'content'                => '<p>Image should be lazy loaded: <img src="/path/to/image.jpg" alt="an image" /></p>',
            'expected_result'        => '<p>Image should be lazy loaded: <img src="/path/to/image.jpg" alt="an image" loading="lazy"></p>',
        ];

        yield [
            'content'                => '<p>Multiple images: <img src="/path/to/img1.jpg" /><img src="/path/to/img2.jpg" /></p>',
            'expected_result'        => '<p>Multiple images: <img src="/path/to/img1.jpg" loading="lazy"><img src="/path/to/img2.jpg" loading="lazy"></p>',
        ];

        yield [
            'content'                => '<p>Image with VML tags:<!-- [if gte vml 1]><v:shape id="Image_x0020_4" o:spid="_x0000_i1027" type="#_x0000_t75" alt="Logo" style="width:71.5pt;height:71.5pt"><v:imagedata src="/path/to/img3.jpg" o:href="cid:image003.jpg@01DC8574.422C43D0"/></v:shape><![endif]--><!-- [if !vml]--><img src="/path/to/img4.jpg" o:title="an image" /><!-- [endif]--></p>',
            'expected_result'        => '<p>Image with VML tags:<img src="/path/to/img4.jpg" loading="lazy"></p>',
        ];

        yield [
            'content' => str_repeat('<p>Complex case to stress the regex engine:'
                . '<img src="/path/to/image1.jpg" alt="an image" />'
                . '<img src="/path/to/image2.jpg" alt="an image" />'
                . '<img src="/path/to/image3.jpg" alt="an image" />'
                . '<!--[if !vml]>'
                  . '<img src="/path/to/image4.jpg" alt="an image" />'
                  . '<img src="/path/to/image5.jpg" alt="an image" />'
                  . '<img src="/path/to/image6.jpg" alt="an image" />'
                . '<![endif]-->'
                . '</p>', 1000),
            'expected_result' => str_repeat('<p>Complex case to stress the regex engine:'
                . '<img src="/path/to/image1.jpg" alt="an image" loading="lazy">'
                . '<img src="/path/to/image2.jpg" alt="an image" loading="lazy">'
                . '<img src="/path/to/image3.jpg" alt="an image" loading="lazy">'
                . '</p>', 1000),
        ];

        yield [
            'content'                => '<a href="mailto:?subject=[GLPI #1234]&amp;cc=glpi@test.fr">[GLPI #1234]</a>',
            'expected_result'        => '<a href="mailto:?subject&#61;[GLPI%20#1234]&amp;cc&#61;glpi&#64;test.fr">[GLPI #1234]</a>',
        ];

        global $CFG_GLPI;
        yield [
            'content'                => '<span contenteditable="false" data-user-mention="true" data-user-id="5">@normal</span>',
            'expected_result'        => '<a class="user-mention" href="' . $CFG_GLPI['root_doc'] . '/front/user.form.php?id=5">@normal</a>',
        ];

        // Video embed placeholders are materialized unconditionally (a placeholder with
        // no rendering would leave the user with no access to the video). The inert
        // form is asserted in the getSafeHtml provider instead.
        yield 'Video placeholder is materialized as a sandboxed iframe' => [
            'content'                => '<p>Watch this:</p><div data-video-provider="youtube" data-video-id="dQw4w9WgXcQ"></div>',
            'expected_result'        => '<p>Watch this:</p><div class="video-embed-wrapper"><iframe src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ" title="YouTube video player" loading="lazy" allowfullscreen sandbox="allow-scripts allow-same-origin allow-presentation"></iframe></div>',
        ];

        yield 'Direct video placeholder is materialized as a <video>' => [
            'content'                => '<p>Watch this:</p><div data-video-provider="video" data-video-src="https://cdn.example.com/clip.mp4"></div>',
            'expected_result'        => '<p>Watch this:</p><div class="video-embed-wrapper"><video src="https://cdn.example.com/clip.mp4" title="Embedded video" controls preload="metadata"></video></div>',
        ];

        yield 'Direct video with disallowed scheme is dropped' => [
            'content'                => '<p>Before</p><div data-video-provider="video" data-video-src="javascript:alert(1)//x.mp4"></div><p>After</p>',
            'expected_result'        => '<p>Before</p><p>After</p>',
        ];

        yield 'Unknown provider is dropped' => [
            'content'                => '<p>Before</p><div data-video-provider="malicious" data-video-id="exploit"></div><p>After</p>',
            'expected_result'        => '<p>Before</p><p>After</p>',
        ];

        // XSS payloads: assert the exact neutralized output rather than a set of
        // "does not contain" checks — the sanitized result inherently proves no
        // script / handler / disallowed scheme survived.
        yield 'XSS: inline script tag is stripped' => [
            'content'                => '<p>Hello</p><script>alert("xss")</script>',
            'expected_result'        => '<p>Hello</p>',
        ];
        yield 'XSS: img onerror handler is stripped' => [
            'content'                => '<img src="x" onerror="alert(1)">',
            'expected_result'        => '<img src="x" loading="lazy">',
        ];
        yield 'XSS: svg onload handler is stripped' => [
            'content'                => '<svg onload="alert(1)"></svg>',
            'expected_result'        => '<p>&lt;svg onload&#61;&#34;alert(1)&#34;&gt;&lt;/svg&gt;</p>',
        ];
        yield 'XSS: javascript: scheme in href is stripped' => [
            'content'                => '<a href="javascript:alert(1)">click</a>',
            'expected_result'        => '<a>click</a>',
        ];
        yield 'XSS: data: scheme iframe is stripped' => [
            'content'                => '<iframe src="data:text/html,<script>alert(1)</script>"></iframe>',
            'expected_result'        => '<p>&lt;iframe src&#61;&#34;data:text/html,&lt;script&gt;alert(1)&lt;/script&gt;&#34;&gt;&lt;/iframe&gt;</p>',
        ];
        yield 'XSS: attribute breakout on video placeholder provider is dropped' => [
            'content'                => '<div data-video-provider="youtube&quot; onclick=&quot;alert(1)" data-video-id="dQw4w9WgXcQ"></div>',
            'expected_result'        => '',
        ];
        yield 'XSS: attribute breakout on video placeholder id is dropped' => [
            'content'                => '<div data-video-provider="youtube" data-video-id="x&quot;><script>alert(1)</script>"></div>',
            'expected_result'        => '',
        ];
        yield 'XSS: unknown provider with script payload in body is dropped' => [
            'content'                => '<div data-video-provider="evil" data-video-id="x"><script>alert(1)</script></div>',
            'expected_result'        => '',
        ];
        yield 'XSS: script in placeholder body is stripped, then the empty placeholder is materialized' => [
            'content'                => '<div data-video-provider="youtube" data-video-id="dQw4w9WgXcQ"><script>alert(1)</script></div>',
            'expected_result'        => '<div class="video-embed-wrapper"><iframe src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ" title="YouTube video player" loading="lazy" allowfullscreen sandbox="allow-scripts allow-same-origin allow-presentation"></iframe></div>',
        ];
        // A non-empty placeholder (here a leftover nested <div> after the script is
        // stripped) is NOT materialized: renderAll only rewrites empty placeholders,
        // so no iframe is produced and the inert markup is left as-is.
        yield 'XSS: nested div in placeholder body is not materialized' => [
            'content'                => '<div data-video-provider="youtube" data-video-id="dQw4w9WgXcQ"><div></div><script>alert(1)</script></div>',
            'expected_result'        => '<div data-video-provider="youtube" data-video-id="dQw4w9WgXcQ"><div></div></div>',
        ];
    }

    #[DataProvider('getEnhancedHtmlProvider')]
    public function testGetEnhancedHtml(string $content, string $expected_result, array $extra_params = [])
    {
        $richtext = new RichText();

        $save_pcre_backtrack_limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', 100); // Lower limit to ensure the effectiveness of regex
        try {
            $this->assertEquals(100, ini_get('pcre.backtrack_limit'));

            $result = $richtext->getEnhancedHtml($content, ['text_maxsize' => 0] + $extra_params);
        } finally {
            // Restore the limit even if an error occurs, to not affect other tests
            ini_set('pcre.backtrack_limit', $save_pcre_backtrack_limit);
        }

        $this->assertEquals(
            $expected_result,
            $result,
        );
    }

    public function testGetEnhancedHtmlReplacesImagesByGallery(): void
    {
        global $CFG_GLPI;

        $this->login();
        $document = $this->createImageDocument();
        $src = $CFG_GLPI['root_doc'] . '/front/document.send.php?docid=' . $document->getID() . '&amp;itemtype=Ticket&amp;items_id=1';
        $content = <<<HTML
<p>Screenshot: <a href="{$src}" target="_blank"><img alt="screenshot" width="40" src="{$src}" /></a></p>
HTML;

        $result = RichText::getEnhancedHtml($content, ['images_gallery' => true]);

        // The link to the image is replaced by a gallery item, and its URLs are not encoded twice
        $this->assertStringNotContainsString('<img alt="screenshot"', $result);
        $this->assertStringContainsString("<a href='{$src}' itemprop='contentUrl' data-index='0'>", $result);
        $this->assertStringContainsString("<img src='{$src}' itemprop='thumbnail' loading='lazy'", $result);
    }

    public static function galleryThumbnailSizeProvider(): iterable
    {
        yield 'no size in the content' => [
            'size_attributes'     => '',
            'expected_attributes' => "width='67' height='71' style='aspect-ratio: 67 / 71'",
        ];
        yield 'width only' => [
            'size_attributes'     => 'width="40"',
            'expected_attributes' => "width='40' height='42' style='aspect-ratio: 40 / 42'",
        ];
        yield 'height only' => [
            'size_attributes'     => 'height="35"',
            'expected_attributes' => "width='33' height='35' style='aspect-ratio: 33 / 35'",
        ];
        yield 'width and height' => [
            'size_attributes'     => 'width="40" height="20"',
            'expected_attributes' => "width='40' height='20' style='aspect-ratio: 40 / 20'",
        ];
    }

    #[DataProvider('galleryThumbnailSizeProvider')]
    public function testGalleryThumbnailHasBothDimensions(string $size_attributes, string $expected_attributes): void
    {
        global $CFG_GLPI;

        $this->login();
        $document = $this->createImageDocument();
        $src = $CFG_GLPI['root_doc'] . '/front/document.send.php?docid=' . $document->getID();
        $content = <<<HTML
<p><a href="{$src}" target="_blank"><img alt="screenshot" {$size_attributes} src="{$src}" /></a></p>
HTML;

        $result = RichText::getEnhancedHtml($content, ['images_gallery' => true]);

        // Without its two dimensions, the image has no reserved box and moves the content when it is loaded.
        // Without an explicit ratio, it takes the ratio of the file once loaded, whatever its attributes are.
        $this->assertStringContainsString(
            "<img src='{$src}' itemprop='thumbnail' loading='lazy' {$expected_attributes}>",
            $result
        );
    }

    public static function rotatedGalleryImageProvider(): iterable
    {
        // The image is stored as 60x120
        foreach ([1, 4, 9] as $orientation) {
            yield "orientation $orientation, not rotated by 90 degrees" => [
                'orientation'         => $orientation,
                'size_attributes'     => '',
                'expected_attributes' => "width='60' height='120' style='aspect-ratio: 60 / 120'",
                'expected_size'       => '"w":60,"h":120',
            ];
        }
        foreach ([5, 6, 7, 8] as $orientation) {
            yield "orientation $orientation, rotated by 90 degrees" => [
                'orientation'         => $orientation,
                'size_attributes'     => '',
                'expected_attributes' => "width='120' height='60' style='aspect-ratio: 120 / 60'",
                'expected_size'       => '"w":120,"h":60',
            ];
        }
        yield 'rotated, width only' => [
            'orientation'         => 6,
            'size_attributes'     => 'width="40"',
            'expected_attributes' => "width='40' height='20' style='aspect-ratio: 40 / 20'",
            'expected_size'       => '"w":120,"h":60',
        ];
        yield 'rotated, width and height' => [
            'orientation'         => 6,
            'size_attributes'     => 'width="50" height="30"',
            'expected_attributes' => "width='50' height='30' style='aspect-ratio: 50 / 30'",
            'expected_size'       => '"w":120,"h":60',
        ];
    }

    #[DataProvider('rotatedGalleryImageProvider')]
    #[RequiresPhpExtension('exif')]
    public function testGalleryFollowsTheExifOrientation(
        int $orientation,
        string $size_attributes,
        string $expected_attributes,
        string $expected_size
    ): void {
        global $CFG_GLPI;

        // EXIF tag 0x0112, one short value: 6 in the fixture
        $orientation_tag = "\x01\x12\x00\x03\x00\x00\x00\x01\x00";
        $contents = str_replace(
            $orientation_tag . chr(6),
            $orientation_tag . chr($orientation),
            file_get_contents(FIXTURE_DIR . '/uploads/rotated.jpg'),
            $count
        );
        $this->assertSame(1, $count);

        $this->login();
        $document = $this->createImageDocument('rotated.jpg', $contents);
        $src = $CFG_GLPI['root_doc'] . '/front/document.send.php?docid=' . $document->getID();
        $content = <<<HTML
<p><a href="{$src}" target="_blank"><img alt="photo" {$size_attributes} src="{$src}" /></a></p>
HTML;

        $result = RichText::getEnhancedHtml($content, ['images_gallery' => true]);

        $this->assertStringContainsString(
            "<img src='{$src}' itemprop='thumbnail' loading='lazy' {$expected_attributes}>",
            $result
        );
        $this->assertStringContainsString($expected_size, $result);
    }

    public function testGalleryFollowsTheRightToViewTheImage(): void
    {
        global $CFG_GLPI;

        // The document belongs to another user, and the reader has no right on the documents
        $this->login();
        $document = $this->createImageDocument();

        $this->login('post-only', 'postonly');
        $this->assertFalse($document->canViewFile());
        $ticket = new Ticket();
        $tickets_id = $ticket->add(['name' => 'Ticket with an image', 'content' => 'Ticket with an image']);
        $this->assertGreaterThan(0, $tickets_id);

        $this->login();
        $this->createItem(Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => Ticket::class,
            'items_id'     => $tickets_id,
        ]);

        $this->login('post-only', 'postonly');
        $src = $CFG_GLPI['root_doc'] . '/front/document.send.php?docid=' . $document->getID();
        $render = static fn(string $src): string => RichText::getEnhancedHtml(
            '<p><a href="' . $src . '" target="_blank"><img alt="screenshot" src="' . $src . '" /></a></p>',
            ['images_gallery' => true]
        );

        // Without its ticket, the image cannot be downloaded: it is left as it is, as its size would already tell
        // something about the file
        $result = $render($src);
        $this->assertStringContainsString('<img alt="screenshot"', $result);
        $this->assertStringNotContainsString("itemprop='thumbnail'", $result);
        $this->assertStringNotContainsString('"w":67', $result);

        // From its ticket, it can be: same check as the one of `front/document.send.php`
        $result = $render($src . '&amp;itemtype=Ticket&amp;items_id=' . $tickets_id);
        $this->assertStringContainsString("itemprop='thumbnail' loading='lazy' width='67' height='71'", $result);
    }

    public function testGalleryDataCannotBreakItsScript(): void
    {
        global $CFG_GLPI;

        $this->login();
        $document = $this->createImageDocument();
        $src = $CFG_GLPI['root_doc'] . '/front/document.send.php?docid=' . $document->getID() . '&amp;x=&lt;!--&lt;script&gt;';
        $content = <<<HTML
<p><a href="{$src}" target="_blank"><img alt="screenshot" src="{$src}" /></a></p>
HTML;

        $result = RichText::getEnhancedHtml($content, ['images_gallery' => true]);

        // The URL of the image is written in a script block, where `<!--<script>` would keep the block open and
        // swallow the rest of the page
        $this->assertStringContainsString("itemprop='thumbnail'", $result);
        $this->assertStringNotContainsString('<!--<script>', $result);

        // It is still the same URL once the data is read
        $this->assertSame(1, preg_match('/dataSource: (\[.*\]),/', $result, $matches));
        $this->assertSame(html_entity_decode($src), json_decode($matches[1], true)[0]['src']);
    }

    /**
     * Creates a document from an image of the fixtures, by default a 67 x 71 one.
     */
    private function createImageDocument(string $filename = 'foo.png', ?string $contents = null): Document
    {
        file_put_contents(
            GLPI_TMP_DIR . '/' . $filename,
            $contents ?? file_get_contents(FIXTURE_DIR . '/uploads/' . $filename)
        );

        $document = new Document();
        $document->add([
            'filename'         => $filename,
            '_filename'        => [$filename],
            '_tag_filename'    => [Rule::getUuid()],
            '_prefix_filename' => ['5e5e92ffd9bd91.11111111'],
        ]);
        $this->assertFalse($document->isNewItem());

        return $document;
    }

}
