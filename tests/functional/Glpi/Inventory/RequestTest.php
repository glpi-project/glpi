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

namespace tests\units\Glpi\Inventory;

use Glpi\Inventory\Request;
use Glpi\Plugin\Hooks;
use Glpi\Tests\GLPITestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\json_decode;
use function Safe\json_encode;

class RequestTest extends GLPITestCase
{
    public function testConstructor(): void
    {
        //no mode without content
        $request = new Request();
        $this->assertNull($request->getMode());
        $this->assertSame("", $request->getResponse());

        //no mode with content
        $request->addToResponse(["something" => "some content"]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Mode has not been set');
        $this->assertNull($request->getResponse());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Mode has not been set');
        $this->assertNull($request->getContentType());

        //XML mode
        $request = new Request();
        $request->handleContentType('application/xml');
        $this->assertSame(Request::XML_MODE, $request->getMode());
        $this->assertSame("<?xml version=\"1.0\"?>\n<REPLY/>", $request->getResponse());
        $this->assertSame('application/xml', $request->getContentType());

        //JSON mode
        $request = new Request();
        $request->handleContentType('application/json');
        $this->assertSame(Request::JSON_MODE, $request->getMode());
        $response = [];
        $this->assertSame(json_encode($response), $request->getResponse());
        $this->assertSame('application/json', $request->getContentType());
    }

    public function testProlog(): void
    {
        $data = "<?xml version=\"1.0\"?>\n<REQUEST><DEVICEID>tested-device</DEVICEID><QUERY>PROLOG</QUERY></REQUEST>";
        $request = new Request();
        $request->handleContentType('application/xml');
        $request->handleRequest($data);
        $this->assertSame("<?xml version=\"1.0\"?>\n<REPLY><PROLOG_FREQ>24</PROLOG_FREQ><RESPONSE>SEND</RESPONSE></REPLY>", $request->getResponse());
    }

    /**
     * @return array<int, array<string, string>>
     */
    public static function queriesProvider(): array
    {
        return [
            ['query' => 'INVENTORY'], //Request::INVENT_QUERY | Request::INVENT_ACTION
            ['query' => 'PROLOG'], //Request::PROLOG_QUERY
            ['query' => 'SNMPQUERY'], //Request::OLD_SNMP_QUERY
            ['query' => 'SNMP'], //Request::SNMP_QUERY
            ['query' => 'NETDISCOVERY'], //Request::NETDISCOVERY_ACTION
            ['query' => 'inventory'], //Request::INVENT_QUERY | Request::INVENT_ACTION
            ['query' => 'prolog'], //Request::PROLOG_QUERY
            ['query' => 'netinventory'], //Request::NETINV_ACTION
        ];
    }

    /**
     * Test known queries
     */
    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('queriesProvider')]
    public function testSnmpQuery($query): void
    {
        $data = "<?xml version=\"1.0\"?>\n<REQUEST><DEVICEID>tested-device</DEVICEID><CONTENT><DEVICE></DEVICE></CONTENT><QUERY>$query</QUERY></REQUEST>";

        $request = $this->getMockBuilder(Request::class)
            ->onlyMethods(['inventory', 'prolog'])
            ->getMock();
        $request->method('inventory')->willReturnCallback(function (): void {
            return;
        });
        $request->method('prolog')->willReturnCallback(function (): void {
            return;
        });

        $request->handleContentType('Application/xml');
        $request->handleRequest($data);
        $this->assertSame("<?xml version=\"1.0\"?>\n<REPLY/>", $request->getResponse());
    }

    /**
     * @return array<int, array<string, string>>
     */
    public static function unhandledQueriesProvider(): array
    {
        return [
            ['query' => 'register'], //Request::REGISTER_ACTION
            ['query' => 'esx'], //Request::ESX_ACTION
            ['query' => 'collect'], //Request::COLLECT_ACTION
            ['query' => 'deploy'], //Request:: DEPLOY_ACTION
            ['query' => 'wakeonlan'], //Request::WOL_ACTION
            ['query' => 'unknown'],
        ];
    }

    /**
     * Test unknown queries
     */
    #[DataProvider('unhandledQueriesProvider')]
    public function testWrongQuery($query): void
    {
        $data = "<?xml version=\"1.0\"?>\n<REQUEST><DEVICEID>tested-device</DEVICEID><QUERY>$query</QUERY></REQUEST>";
        $request = new Request();
        $request->handleContentType('application/xml');
        $request->handleRequest($data);
        $this->assertSame(501, $request->getHttpResponseCode());
        $this->assertSame("<?xml version=\"1.0\"?>\n<REPLY><ERROR><![CDATA[Query '$query' is not supported.]]></ERROR></REPLY>", $request->getResponse());
    }

    public function testAddError(): void
    {
        $request = new Request();
        $request->handleContentType('application/xml');
        $request->addError('Something went wrong.');
        $this->assertSame("<?xml version=\"1.0\"?>\n<REPLY><ERROR><![CDATA[Something went wrong.]]></ERROR></REPLY>", $request->getResponse());
    }

    public function testAddResponse(): void
    {
        $request = new Request();
        $request->handleContentType('application/xml');
        //to test nodes with attributes
        $request->addToResponse([
            'OPTION' => [
                'NAME' => 'NETDISCOVERY',
                'PARAM' => [
                    'content' => '',
                    'attributes' => [
                        'THREADS_DISCOVERY' => 5,
                        'TIMEOUT' => 1,
                        'PID' => 16,
                    ],
                ],
                'RANGEIP' => [
                    'content' => '',
                    'attributes' => [
                        'ID' => 1,
                        'IPSTART' => '192.168.1.1',
                        'IPEND' => '192.168.1.254',
                        'ENTITY' => 0,
                    ],
                ],
                [
                    'AUTHENTICATION' => [
                        'content' => '',
                        'attributes' => [
                            'ID' => 1,
                            'COMMUNITY' => 'public',
                            'VERSION' => '1',
                            'USERNAME' => '',
                            'AUTHPROTOCOL' => '',
                            'AUTHPASSPHRASE' => '',
                            'PRIVPROTOCOL' => '',
                            'PRIVPASSPHRASE' => '',
                        ],
                    ],
                ], [
                    'AUTHENTICATION' => [
                        'content' => '',
                        'attributes' => [
                            'ID' => 2,
                            'COMMUNITY' => 'public',
                            'VERSION' => '2c',
                            'USERNAME' => '',
                            'AUTHPROTOCOL' => '',
                            'AUTHPASSPHRASE' => '',
                            'PRIVPROTOCOL' => '',
                            'PRIVPASSPHRASE' => '',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame(
            "<?xml version=\"1.0\"?>\n<REPLY><OPTION><NAME>NETDISCOVERY</NAME><PARAM THREADS_DISCOVERY=\"5\" TIMEOUT=\"1\" PID=\"16\"/><RANGEIP ID=\"1\" IPSTART=\"192.168.1.1\" IPEND=\"192.168.1.254\" ENTITY=\"0\"/><AUTHENTICATION ID=\"1\" COMMUNITY=\"public\" VERSION=\"1\" USERNAME=\"\" AUTHPROTOCOL=\"\" AUTHPASSPHRASE=\"\" PRIVPROTOCOL=\"\" PRIVPASSPHRASE=\"\"/><AUTHENTICATION ID=\"2\" COMMUNITY=\"public\" VERSION=\"2c\" USERNAME=\"\" AUTHPROTOCOL=\"\" AUTHPASSPHRASE=\"\" PRIVPROTOCOL=\"\" PRIVPASSPHRASE=\"\"/></OPTION></REPLY>",
            $request->getResponse()
        );
    }

    /**
     * @return array<int, array{function: string, mime: string}>
     */
    public static function compressionProvider(): array
    {
        return [
            [
                'function' => 'gzcompress',
                'mime' => 'application/x-compress-zlib',
            ], [
                'function' => 'gzcompress',
                'mime' => 'application/x-zlib',
            ], [
                'function' => 'gzencode',
                'mime' => 'application/x-gzip',
            ], [
                'function' => 'gzencode',
                'mime' => 'application/x-compress-gzip',
            ], [
                'function' => 'gzdeflate',
                'mime' => 'application/x-compress-deflate',
            ], [
                'function' => 'gzdeflate',
                'mime' => 'application/x-deflate',
            ],
        ];
    }

    public static function specialCharsProvider(): iterable
    {
        //see https://github.com/glpi-project/glpi-inventory-plugin/issues/936
        yield 'ampersand' => [
            'value'         => '12345&67890',
            'in_element'    => '12345&amp;67890',
            'in_attribute'  => '12345&amp;67890',
        ];
        yield 'encoded ampersand' => [
            'value'         => 'foo&amp;bar',
            'in_element'    => 'foo&amp;amp;bar',
            'in_attribute'  => 'foo&amp;amp;bar',
        ];
        yield 'numeric entity' => [
            'value'         => 'a&#38;b',
            'in_element'    => 'a&amp;#38;b',
            'in_attribute'  => 'a&amp;#38;b',
        ];
        yield 'angle brackets' => [
            'value'         => 'a<b>c',
            'in_element'    => 'a&lt;b&gt;c',
            'in_attribute'  => 'a&lt;b&gt;c',
        ];
        //double quotes only need escaping inside an attribute value
        yield 'quotes' => [
            'value'         => 'p"q\'r',
            'in_element'    => 'p"q\'r',
            'in_attribute'  => 'p&quot;q\'r',
        ];
        //the response DOMDocument carries no encoding declaration, so libxml
        //serializes non-ASCII characters as numeric entities
        yield 'accents' => [
            'value'         => 'café crème',
            'in_element'    => 'caf&#xE9; cr&#xE8;me',
            'in_attribute'  => 'caf&#xE9; cr&#xE8;me',
        ];
    }

    /**
     * Special characters must be escaped, both in element contents and in
     * attribute values, and the agent must read back exactly what was stored.
     */
    #[DataProvider('specialCharsProvider')]
    public function testAddResponseEscapesSpecialChars(string $value, string $in_element, string $in_attribute)
    {
        $request = new Request();
        $request->handleContentType('application/xml');
        $request->addToResponse([
            'AUTHENTICATION' => [
                'PRIVPASSPHRASE' => $value,
            ],
        ]);

        $response = $request->getResponse();
        $this->assertSame(
            "<?xml version=\"1.0\"?>\n<REPLY><AUTHENTICATION><PRIVPASSPHRASE>$in_element</PRIVPASSPHRASE></AUTHENTICATION></REPLY>",
            $response
        );

        //the whole point: what the agent parses must match what we sent
        $parsed = simplexml_load_string($response);
        $this->assertNotFalse($parsed, $response);
        $this->assertSame($value, (string) $parsed->AUTHENTICATION->PRIVPASSPHRASE);

        //same value, carried as an attribute
        $request = new Request();
        $request->handleContentType('application/xml');
        $request->addToResponse([
            'AUTHENTICATION' => [
                'content'    => '',
                'attributes' => ['PRIVPASSPHRASE' => $value],
            ],
        ]);

        $response = $request->getResponse();
        $this->assertSame(
            "<?xml version=\"1.0\"?>\n<REPLY><AUTHENTICATION PRIVPASSPHRASE=\"$in_attribute\"/></REPLY>",
            $response
        );

        $parsed = simplexml_load_string($response);
        $this->assertNotFalse($parsed, $response);
        $this->assertSame($value, (string) $parsed->AUTHENTICATION['PRIVPASSPHRASE']);
    }

    /**
     * Empty contents must still be serialized as a self-closing element:
     * appending an empty text node would change the wire format.
     */
    public function testAddResponseKeepsEmptyNodesSelfClosing()
    {
        $request = new Request();
        $request->handleContentType('application/xml');
        $request->addToResponse([
            'AUTHENTICATION' => [
                'USERNAME'       => '',
                'PRIVPASSPHRASE' => null,
            ],
        ]);

        $this->assertSame(
            "<?xml version=\"1.0\"?>\n<REPLY><AUTHENTICATION><USERNAME/><PRIVPASSPHRASE/></AUTHENTICATION></REPLY>",
            $request->getResponse()
        );
    }

    /**
     * Test request compression
     *
     * @param string $function Compression method to use
     * @param string $mime     Mime type to set
     */
    #[DataProvider('compressionProvider')]
    public function testCompression(string $function, string $mime): void
    {
        $data = "<?xml version=\"1.0\"?>\n<REQUEST><DEVICEID>tested-device</DEVICEID><QUERY>PROLOG</QUERY></REQUEST>";
        $cdata = $function($data);

        $request = new Request();
        $request->handleContentType($mime);
        $request->handleRequest($cdata);
        $this->assertSame('tested-device', $request->getDeviceID());
        $this->assertSame($function("<?xml version=\"1.0\"?>\n<REPLY><PROLOG_FREQ>24</PROLOG_FREQ><RESPONSE>SEND</RESPONSE></REPLY>"), $request->getResponse());
    }

    public function testGetConfigurationFromHook(): void
    {
        global $PLUGIN_HOOKS;

        $captured_content = null;
        $PLUGIN_HOOKS[Hooks::INVENTORY_GET_CONFIGURATION]['tester'] = function (array $params) use (&$captured_content) {
            $captured_content = $params['content'];
            $params['response'] = [
                'configValidityPeriod' => 600,
                'schedule' => [
                    [
                        'task' => 'Deploy',
                        'remote' => 'https://server/plugins/deploy/',
                    ],
                ],
            ];
            return $params;
        };

        try {
            $data = json_encode([
                'action' => 'configuration',
                'deviceid' => 'tested-device',
                'machineid' => 'machine-1',
                'task' => 'Deploy[v1.0]',
            ]);

            $request = new Request();
            $request->handleContentType('application/json');
            $request->handleRequest($data);

            $this->assertSame(200, $request->getHttpResponseCode());
            $this->assertNotNull($captured_content);
            $this->assertSame('machine-1', $captured_content->machineid);

            $response = json_decode($request->getResponse(), true);
            $this->assertArrayHasKey('response', $response);
            $this->assertSame(600, $response['response']['configValidityPeriod']);
            $this->assertSame('Deploy', $response['response']['schedule'][0]['task']);
            $this->assertSame('https://server/plugins/deploy/', $response['response']['schedule'][0]['remote']);
        } finally {
            unset($PLUGIN_HOOKS[Hooks::INVENTORY_GET_CONFIGURATION]['tester']);
        }
    }

    public function testGetConfigurationFromHookErrors(): void
    {
        global $PLUGIN_HOOKS;

        $errors = new class implements \Countable, \Stringable {
            public function count(): int
            {
                return 1;
            }

            public function __toString(): string
            {
                return 'Configuration not available';
            }
        };

        $PLUGIN_HOOKS[Hooks::INVENTORY_GET_CONFIGURATION]['tester'] = function (array $params) use ($errors) {
            $params['errors'] = $errors;
            return $params;
        };

        try {
            $data = json_encode([
                'action' => 'configuration',
                'deviceid' => 'tested-device',
            ]);

            $request = new Request();
            $request->handleContentType('application/json');
            $request->handleRequest($data);

            $this->assertSame(400, $request->getHttpResponseCode());
            $response = json_decode($request->getResponse(), true);
            $this->assertSame('error', $response['status']);
            $this->assertSame('Configuration not available', $response['message']);
        } finally {
            unset($PLUGIN_HOOKS[Hooks::INVENTORY_GET_CONFIGURATION]['tester']);
        }
    }

    public function testGetConfigurationFallbackOnEmptyHookResponse(): void
    {
        global $PLUGIN_HOOKS;

        $hook_called = false;
        $PLUGIN_HOOKS[Hooks::INVENTORY_GET_CONFIGURATION]['tester'] = function (array $params) use (&$hook_called) {
            $hook_called = true;
            return $params;
        };

        try {
            $data = json_encode([
                'action' => 'configuration',
                'deviceid' => 'tested-device',
            ]);

            $request = new Request();
            $request->handleContentType('application/json');
            $request->handleRequest($data);

            $this->assertTrue($hook_called);
            $this->assertSame(501, $request->getHttpResponseCode());
            $response = json_decode($request->getResponse(), true);
            $this->assertSame('error', $response['status']);
            $this->assertSame("Query 'configuration' is not supported.", $response['message']);
        } finally {
            unset($PLUGIN_HOOKS[Hooks::INVENTORY_GET_CONFIGURATION]['tester']);
        }
    }

    public function testGetConfigurationWithoutHookReturnsUnsupported(): void
    {
        $data = "<?xml version=\"1.0\"?>\n<REQUEST><DEVICEID>tested-device</DEVICEID><QUERY>configuration</QUERY></REQUEST>";

        $request = new Request();
        $request->handleContentType('application/xml');
        $request->handleRequest($data);

        $this->assertSame(501, $request->getHttpResponseCode());
        $this->assertSame(
            "<?xml version=\"1.0\"?>\n<REPLY><ERROR><![CDATA[Query 'configuration' is not supported.]]></ERROR></REPLY>",
            $request->getResponse()
        );
    }
}
