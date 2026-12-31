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

namespace Glpi\Api\HL\Controller;

use Change;
use CommonDropdown;
use CommonITILObject;
use Config;
use DocumentCategory;
use DocumentType;
use Entity;
use Glpi\Api\HL\Doc as Doc;
use Glpi\Api\HL\Middleware\CookieAuthMiddleware;
use Glpi\Api\HL\OpenAPIGenerator;
use Glpi\Api\HL\Route;
use Glpi\Api\HL\Router;
use Glpi\Api\HL\RouteVersion;
use Glpi\Application\Environment;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Error\ErrorHandler;
use Glpi\Http\JSONResponse;
use Glpi\Http\Request;
use Glpi\Http\Response;
use Glpi\OAuth\Server;
use Glpi\System\Status\StatusChecker;
use Glpi\Toolbox\MarkdownRenderer;
use Html;
use JsonException;
use Laminas\I18n\Translator\TextDomain;
use League\OAuth2\Server\Exception\OAuthServerException;
use Planning;
use Problem;
use Profile;
use ProfileRight;
use RequestType;
use Session;
use Throwable;
use Ticket;
use Transfer;
use User;

use function Safe\array_replace_recursive;
use function Safe\fclose;
use function Safe\file_get_contents;
use function Safe\fopen;
use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\preg_replace;
use function Safe\strtotime;

final class CoreController extends AbstractController
{
    public static function getRawKnownSchemas(): array
    {
        $transfer_keep_option = [
            'type' => Doc\Schema::TYPE_INTEGER,
            'default' => 0,
            'enum' => [0, 1],
            'description' => <<<EOT
- 0: Delete permanently
- 1: Keep
EOT,
        ];
        $transfer_clean_option = [
            'type' => Doc\Schema::TYPE_INTEGER,
            'default' => 0,
            'enum' => [0, 1, 2],
            'description' => <<<EOT
- 0: Keep
- 1: Put in trashbin
- 2: Delete permanently
EOT,
        ];
        $transfer_connection_option = [
            'type' => Doc\Schema::TYPE_INTEGER,
            'default' => 0,
            'enum' => [0, 1, 2],
            'description' => <<<EOT
- 0: Delete permanently
- 1: Disconnect
- 2: Keep
EOT,
        ];

        $session_schema = [
            'x-version-introduced' => '2.0',
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'current_time' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'user_id' => ['type' => Doc\Schema::TYPE_INTEGER],
                'use_mode' => ['type' => Doc\Schema::TYPE_INTEGER],
                'friendly_name' => ['type' => Doc\Schema::TYPE_STRING],
                'name' => ['type' => Doc\Schema::TYPE_STRING],
                'real_name' => ['type' => Doc\Schema::TYPE_STRING],
                'first_name' => ['type' => Doc\Schema::TYPE_STRING],
                'default_entity' => ['type' => Doc\Schema::TYPE_INTEGER],
                'profiles' => ['type' => Doc\Schema::TYPE_ARRAY, 'items' => ['type' => Doc\Schema::TYPE_INTEGER]],
                'active_entities' => ['type' => Doc\Schema::TYPE_ARRAY, 'items' => ['type' => Doc\Schema::TYPE_INTEGER]],
                'active_profile' => [
                    'type' => Doc\Schema::TYPE_OBJECT,
                    'properties' => [
                        'id' => ['type' => Doc\Schema::TYPE_INTEGER],
                        'name' => ['type' => Doc\Schema::TYPE_STRING],
                        'interface' => ['type' => Doc\Schema::TYPE_STRING],
                        'rights' => [
                            'type' => Doc\Schema::TYPE_OBJECT,
                            'x-version-introduced' => '2.2',
                            'description' => 'Rights associated with the active profile. Each right value is an integer with the individual bitwise flags combined by OR depending on the specific right.',
                            'properties' => [
                                // Filled dynamically below
                            ],
                        ],
                        'helpdesk_hardware' => [
                            'type' => Doc\Schema::TYPE_INTEGER,
                            'x-version-introduced' => '2.3',
                            'enum' => [0, 1, 2, 3],
                            'description' => <<<EOT
                                Indicates the level of rights the user has regarding associating assets with assistance items (like tickets). Possible values:
                                - 0: Cannot associate any assets with assistance items
                                - 1: Can link their own assets with assistance items
                                - 2: Can link any assets with assistance items
                                - 3: Same as 2 but may see both "My devices" and "All items" in the web interface when associating assets with assistance items
                                See 'helpdesk_item_type' for which item types can be associated when helpdesk_hardware is greater than 0.
EOT,
                        ],
                        'helpdesk_item_type' => [
                            'type' => Doc\Schema::TYPE_STRING,
                            'x-version-introduced' => '2.3',
                            'description' => 'If helpdesk_hardware is greater than 0, this is a JSON-encoded string which indicates the item types that the user can associate with assistance items.',
                        ],
                        'managed_domainrecordtypes' => [
                            'type' => Doc\Schema::TYPE_STRING,
                            'x-version-introduced' => '2.3',
                            'description' => 'A JSON-encoded string which indicates the IDs of domain record types that the user can manage. An array element with a value of -1 indicates that the user can manage all domain record types.',
                        ],
                        'ticket_status' => [
                            'type' => Doc\Schema::TYPE_STRING,
                            'x-version-introduced' => '2.3',
                            'description' => 'JSON encoded object which indicates the status transitions the user can perform for tickets. For example, if the user can close a ticket that is solved. The keys are the source statuses. The values are an object with the keys as the target statuses and values as booleans indicating if it is allowed.',
                        ],
                        'change_status' => [
                            'type' => Doc\Schema::TYPE_STRING,
                            'x-version-introduced' => '2.3',
                            'description' => 'JSON encoded object which indicates the status transitions the user can perform for changes. For example, if the user can close a change that is resolved. The keys are the source statuses. The values are an object with the keys as the target statuses and values as booleans indicating if it is allowed.',
                        ],
                        'problem_status' => [
                            'type' => Doc\Schema::TYPE_STRING,
                            'x-version-introduced' => '2.3',
                            'description' => 'JSON encoded object which indicates the status transitions the user can perform for problems. For example, if the user can close a problem that is resolved. The keys are the source statuses. The values are an object with the keys as the target statuses and values as booleans indicating if it is allowed.',
                        ],
                    ],
                ],
                'active_entity' => [
                    'type' => Doc\Schema::TYPE_OBJECT,
                    'properties' => [
                        'id' => ['type' => Doc\Schema::TYPE_INTEGER],
                        'short_name' => ['type' => Doc\Schema::TYPE_STRING],
                        'complete_name' => ['type' => Doc\Schema::TYPE_STRING],
                        'recursive' => ['type' => Doc\Schema::TYPE_INTEGER],
                    ],
                ],
                'groups' => [
                    'x-version-introduced' => '2.3',
                    'type' => Doc\Schema::TYPE_ARRAY,
                    'items' => ['type' => Doc\Schema::TYPE_INTEGER],
                ],
            ],
        ];
        $all_right_names = array_keys(ProfileRight::getAllPossibleRights());
        $rights_info = [];
        foreach (Profile::getRightsForForm() as $forms) {
            foreach ($forms as $groups) {
                foreach ($groups as $rights) {
                    foreach ($rights as $right) {
                        if (!array_key_exists($right['field'], $rights_info)) {
                            $rights_info[$right['field']] = $right;
                        }
                    }
                }
            }
        }

        foreach ($all_right_names as $right_name) {
            $right_prop = [
                'type' => Doc\Schema::TYPE_INTEGER,
            ];
            if (array_key_exists($right_name, $rights_info)) {
                $right_prop['description'] = $rights_info[$right_name]['label'] . ' rights. Possible values:';
                $rights = $rights_info[$right_name]['rights'];
                ksort($rights);
                foreach ($rights as $right_bit => $right_label) {
                    if (is_array($right_label)) {
                        $right_label = $right_label['short'];
                    }
                    $right_prop['description'] .= "\n- " . $right_bit . ': ' . $right_label;
                    $right_prop['enum'][] = $right_bit;
                }

                $right_prop['x-label'] = $rights_info[$right_name]['label'];
                $right_prop['x-right-scope'] = $rights_info[$right_name]['scope'];
            }
            $session_schema['properties']['active_profile']['properties']['rights']['properties'][$right_name] = $right_prop;
        }

        return [
            'Session' => $session_schema,
            'SessionSettings' => self::getSessionSettingsSchema(),
            'EntityTransferRecord' => [
                'x-version-introduced' => '2.0',
                'type' => Doc\Schema::TYPE_OBJECT,
                'properties' => [
                    'itemtype' => ['type' => Doc\Schema::TYPE_STRING],
                    'items_id' => ['type' => Doc\Schema::TYPE_INTEGER],
                    'entity' => ['type' => Doc\Schema::TYPE_INTEGER],
                    'options' => [
                        'type' => Doc\Schema::TYPE_OBJECT,
                        'properties' => [
                            'keep_ticket'         => $transfer_connection_option,
                            'keep_networklink'    => $transfer_connection_option,
                            'keep_reservation'    => $transfer_keep_option,
                            'keep_history'        => $transfer_keep_option,
                            'keep_device'         => $transfer_keep_option,
                            'keep_infocom'        => $transfer_keep_option,
                            'keep_dc_monitor'     => $transfer_keep_option,
                            'clean_dc_monitor'    => $transfer_clean_option,
                            'keep_dc_phone'       => $transfer_keep_option,
                            'clean_dc_phone'      => $transfer_clean_option,
                            'keep_dc_peripheral'  => $transfer_keep_option,
                            'clean_dc_peripheral' => $transfer_clean_option,
                            'keep_dc_printer'     => $transfer_keep_option,
                            'clean_dc_printer'    => $transfer_clean_option,
                            'keep_supplier'       => $transfer_keep_option,
                            'clean_supplier'      => $transfer_clean_option,
                            'keep_contact'        => $transfer_keep_option,
                            'clean_contact'       => $transfer_clean_option,
                            'keep_contract'       => $transfer_keep_option,
                            'clean_contract'      => $transfer_clean_option,
                            'keep_disk'           => $transfer_keep_option,
                            'keep_software'       => $transfer_keep_option,
                            'clean_software'      => $transfer_clean_option,
                            'keep_document'       => $transfer_keep_option,
                            'clean_document'      => $transfer_clean_option,
                            'keep_cartridgeitem'  => $transfer_keep_option,
                            'clean_cartridgeitem' => $transfer_clean_option,
                            'keep_cartridge'      => $transfer_keep_option,
                            'keep_consumable'     => $transfer_keep_option,
                            'keep_certificate'    => $transfer_keep_option,
                            'clean_certificate'   => $transfer_clean_option,
                            'lock_updated_fields' => ['type' => Doc\Schema::TYPE_BOOLEAN, 'default' => false],
                            'keep_location'       => $transfer_keep_option,
                        ],
                    ],
                ],
            ],
            'APIInformation' => [
                'x-version-introduced' => '2.0',
                'type' => Doc\Schema::TYPE_OBJECT,
                'properties' => [
                    'message' => ['type' => Doc\Schema::TYPE_STRING],
                    'api_versions' => [
                        'type' => Doc\Schema::TYPE_ARRAY,
                        'items' => [
                            'type' => Doc\Schema::TYPE_OBJECT,
                            'properties' => [
                                'api_version' => ['type' => Doc\Schema::TYPE_STRING],
                                'version' => ['type' => Doc\Schema::TYPE_STRING],
                                'endpoint' => ['type' => Doc\Schema::TYPE_STRING],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function getSessionSettingsSchema(): array
    {
        $levels = range(1, 5);
        $color = ['type' => Doc\Schema::TYPE_STRING, 'pattern' => Doc\Schema::PATTERN_COLOR_HEX];
        $level_list = [
            'type' => Doc\Schema::TYPE_ARRAY,
            'items' => ['type' => Doc\Schema::TYPE_INTEGER, 'enum' => $levels],
        ];
        $duedate_state = [
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'color' => $color,
                'threshold' => ['type' => Doc\Schema::TYPE_INTEGER],
                'unit' => ['type' => Doc\Schema::TYPE_STRING, 'enum' => ['%', 'hours', 'days']],
            ],
        ];
        $task_state = [
            'type' => Doc\Schema::TYPE_INTEGER,
            'enum' => [Planning::INFO, Planning::TODO, Planning::DONE],
        ];
        $priority_by_impact = [
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => array_fill_keys($levels, ['type' => Doc\Schema::TYPE_INTEGER, 'enum' => range(1, 6)]),
        ];

        return [
            'x-version-introduced' => '2.4.0',
            'type' => Doc\Schema::TYPE_OBJECT,
            'description' => 'Settings that apply to the current user. Personal preferences are used when they are set, server values otherwise.',
            'properties' => [
                'glpi_version' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'description' => 'Version of the GLPI server (e.g. 11.0.12)',
                ],
                'language' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'description' => 'Language code (POSIX compliant format e.g. en_US or fr_FR)',
                ],
                'timezone' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'description' => 'Timezone name, or null when the timezone of the server applies',
                ],
                'date_format' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [0, 1, 2],
                    'description' => <<<EOT
                        - 0: YYYY-MM-DD
                        - 1: DD-MM-YYYY
                        - 2: MM-DD-YYYY
EOT,
                ],
                'number_format' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [0, 1, 2, 3, 4],
                    'description' => <<<EOT
                        - 0: 1 234.56
                        - 1: 1,234.56
                        - 2: 1 234,56
                        - 3: 1234.56
                        - 4: 1234,56
EOT,
                ],
                'decimal_number' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'description' => 'Number of decimals to display',
                ],
                'name_format' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [User::REALNAME_BEFORE, User::FIRSTNAME_BEFORE],
                    'description' => <<<EOT
                        - 0: Surname First name
                        - 1: First name Surname
EOT,
                ],
                'timeline_order' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'enum' => [CommonITILObject::TIMELINE_ORDER_NATURAL, CommonITILObject::TIMELINE_ORDER_REVERSE],
                    'description' => <<<EOT
                        - natural: Oldest first
                        - reverse: Newest first
EOT,
                ],
                'timeline_date_format' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [Config::TIMELINE_RELATIVE_DATE, Config::TIMELINE_ABSOLUTE_DATE],
                    'description' => <<<EOT
                        - 0: Relative (e.g. "2 hours ago")
                        - 1: Absolute (e.g. "2025-01-01 14:00")
EOT,
                ],
                'private_followups_by_default' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'private_tasks_by_default' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'default_task_state' => $task_state + [
                    'description' => <<<EOT
                        Default state for new tasks
                        - 0: Information
                        - 1: To do
                        - 2: Done
EOT,
                ],
                'default_task_state_planned' => $task_state + [
                    'description' => 'Default state for new planned tasks. Same values as default_task_state.',
                ],
                'default_requesttype' => [
                    'type' => Doc\Schema::TYPE_OBJECT,
                    'description' => 'Default request source for new tickets',
                    'properties' => [
                        'id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                        'name' => ['type' => Doc\Schema::TYPE_STRING],
                    ],
                ],
                'set_default_requester' => [
                    'type' => Doc\Schema::TYPE_BOOLEAN,
                    'description' => 'Pre-select the user as a requester for new ITIL items, if their rights allow it',
                ],
                'set_default_tech' => [
                    'type' => Doc\Schema::TYPE_BOOLEAN,
                    'description' => 'Pre-select the user as a technician for new ITIL items, if their rights allow it',
                ],
                'priority_colors' => [
                    'type' => Doc\Schema::TYPE_OBJECT,
                    'description' => 'Hex color codes by priority',
                    'properties' => array_fill_keys(range(1, 6), $color),
                ],
                'duedate' => [
                    'type' => Doc\Schema::TYPE_OBJECT,
                    'description' => 'Colors of the due dates. A state applies when the remaining time is below its threshold.',
                    'properties' => [
                        'color_ok' => $color,
                        'warning' => $duedate_state,
                        'critical' => $duedate_state,
                    ],
                ],
                'urgency_levels' => $level_list + ['description' => 'Urgency levels that can be selected'],
                'impact_levels' => $level_list + ['description' => 'Impact levels that can be selected'],
                'priority_matrix' => [
                    'type' => Doc\Schema::TYPE_OBJECT,
                    'description' => 'Priority by urgency, then by impact. For display only: the server computes the priority.',
                    'properties' => array_fill_keys($levels, $priority_by_impact),
                ],
                'planning_step' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'description' => 'Step of the time selectors, in minutes',
                ],
                'planning_begin' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_TIME],
                'planning_end' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_TIME],
                'planning_work_days' => [
                    'type' => Doc\Schema::TYPE_ARRAY,
                    'description' => 'Work days, from 0 (Sunday) to 6 (Saturday)',
                    'items' => ['type' => Doc\Schema::TYPE_INTEGER, 'enum' => range(0, 6)],
                ],
                'document_max_size' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'description' => 'Maximum size of an uploaded document, in bytes',
                ],
                'document_allowed_types' => [
                    'type' => Doc\Schema::TYPE_ARRAY,
                    'description' => 'Document types that can be uploaded. The API checks the MIME type, or the extension of the types that have no MIME type.',
                    'items' => [
                        'type' => Doc\Schema::TYPE_OBJECT,
                        'properties' => [
                            'extension' => ['type' => Doc\Schema::TYPE_STRING],
                            'mime' => ['type' => Doc\Schema::TYPE_STRING],
                        ],
                    ],
                ],
                'documentcategories_id_forticket' => [
                    'type' => Doc\Schema::TYPE_OBJECT,
                    'description' => 'Default category of the documents added to a ticket, or null if none is configured',
                    'properties' => [
                        'id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                        'name' => ['type' => Doc\Schema::TYPE_STRING],
                    ],
                ],
            ],
        ];
    }

    #[Route(path: '/', methods: ['GET'], security_level: Route::SECURITY_NONE, middlewares: [CookieAuthMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'API Homepage. Displays the available API versions and a list of available routes. When logged in, more routes are displayed.',
        responses: [
            new Doc\Response(
                schema: new Doc\SchemaReference('APIInformation'),
                description: 'API information',
            ),
        ]
    )]
    public function index(Request $request): Response
    {
        $data = [
            'message' => 'Welcome to GLPI API',
            'api_versions' => Router::getAPIVersions(),
        ];

        return new JSONResponse($data);
    }

    #[Route(path: '/doc', methods: ['GET'], security_level: Route::SECURITY_NONE, middlewares: [CookieAuthMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(description: 'Displays the API documentation as a Swagger UI HTML page.')]
    public function showDocumentation(Request $request): Response
    {
        global $CFG_GLPI;

        $swagger_content = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>GLPI API Documentation</title>';
        $swagger_content .= Html::script('/lib/swagger-ui.js');
        $swagger_content .= Html::css('/lib/swagger-ui.css');
        $favicon = Html::getPrefixedUrl('/pics/favicon.ico');

        $hlapi_versions = array_filter(Router::getAPIVersions(), static fn($v) => $v['api_version'] !== '1');
        $doc_json_paths = [];
        foreach ($hlapi_versions as $version_info) {
            $is_deprecated = $version_info['deprecated'] ?? false;
            $doc_json_paths[] = [
                'url' => $CFG_GLPI['root_doc'] . '/api.php/v' . $version_info['version'] . '/doc.json',
                'name' => 'v' . $version_info['version'] . ($is_deprecated ? ' (deprecated)' : ''),
                'version' => $version_info['version'],
            ];
        }
        $api_version = $this->getAPIVersion($request);
        // sort by version number descending and keep the current version first to make sure the right version is always selected
        usort($doc_json_paths, static function ($a, $b) use ($api_version) {
            if ($a['version'] === $api_version) {
                return -1;
            }
            if ($b['version'] === $api_version) {
                return 1;
            }
            return version_compare($b['version'], $a['version']);
        });
        $doc_json_paths = json_encode($doc_json_paths, JSON_THROW_ON_ERROR);

        $swagger_content .= <<<HTML
        <link rel="shortcut icon" type="images/x-icon" href="$favicon" />
        </head>
        <body style="margin:0; padding:0;">
            <div id="swagger-ui"></div>
            <script>
                const ui = window.SwaggerUIBundle({
                    urls: {$doc_json_paths},
                    dom_id: '#swagger-ui',
                    presets: [
                      SwaggerUIBundle.presets.apis,
                      SwaggerUIStandalonePreset
                    ],
                    layout: 'StandaloneLayout',
                    docExpansion: 'none',
                    validatorUrl: 'none',
                    filter: true,
                    showExtensions: true,
                    oauth2RedirectUrl: '{$CFG_GLPI['root_doc']}/api.php/swagger-oauth-redirect',
                    // Sort operations by name and then by method
                    operationsSorter: (a, b) => {
                        const method_order = ['get', 'post', 'put', 'patch', 'delete'];
                        if (a.get('path') === b.get('path')) {
                            return method_order.indexOf(a.get('method')) - method_order.indexOf(b.get('method'));
                        }
                        return a.get('path').localeCompare(b.get('path'));
                    },
                    tagsSorter: (a, b) => a.localeCompare(b),
                });
            </script>
        </body>
HTML;

        // Must allow caching since it is a large script, and the documentation won't update often (possibly when plugins change)
        return new Response(200, [
            'Content-Type' => 'text/html',
            'Cache-Control' => 'public, max-age=86400',
        ], $swagger_content);
    }

    #[Route(path: '/doc.json', methods: ['GET'], security_level: Route::SECURITY_NONE, middlewares: [CookieAuthMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(description: 'Get the OpenAPI JSON schema.')]
    public function getOpenAPISchema(Request $request): Response
    {
        $generator = new OpenAPIGenerator(Router::getInstance(), $this->getAPIVersion($request));
        $schema = $generator->getSchema();
        return new JSONResponse($schema);
    }

    #[Route(path: '/getting-started', methods: ['GET'], security_level: Route::SECURITY_NONE, middlewares: [CookieAuthMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(description: 'Displays the general API documentation to get started.')]
    public function showGettingStarted(Request $request): Response
    {
        $documentation_file = GLPI_ROOT . '/resources/api_doc.MD';
        $documentation = file_get_contents($documentation_file);

        $md = new MarkdownRenderer();
        $html_docs = $md->render($documentation);

        // Some very basic replacements to make the HTML look better (Use Tabler/Bootstrap classes)
        // Place tables in a flex column where on lg screens, they take 75% of the width and on xl screens, they take 50% of the width
        $html_docs = preg_replace(
            '/<table>(.*?)<\/table>/s',
            '<div class="d-flex flex-column"><div class="col-12 col-md-8 col-xl-6"><table class="table table-bordered">$1</table></div></div>',
            $html_docs
        );

        $content = Html::includeHeader(
            title: __('API Getting Started'),
            display: false,
        );

        $content .= '<body class="documentation-page"><div id="page"><div class="documentation documentation-large">';
        $content .= $html_docs;
        $content .= '</div></div></body>';

        return new Response(200, [
            'Content-Type' => 'text/html',
        ], $content);
    }

    private function getAllowedMethodsForMatchedRoute(Request $request): array
    {
        // Possible methods excluding OPTIONS
        $methods = ['GET', 'POST', 'PATCH', 'PUT', 'DELETE'];

        $allowed_methods = [];
        $router = Router::getInstance();
        foreach ($methods as $method) {
            $route = $router->match($request->withMethod($method));
            if ($route !== null) {
                // Filter out this route
                $controller = $route->getController();
                $controller_method = $route->getMethod();
                if ($controller === self::class && $controller_method->getShortName() === 'defaultRoute') {
                    continue;
                }
                $allowed_methods[] = $method;
            }
        }
        sort($allowed_methods);
        return $allowed_methods;
    }

    #[Route('/{req}', ['GET', 'POST', 'PATCH', 'PUT', 'DELETE'], ['req' => '.*'], -1)]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'A fallback for when no other endpoint matches the request. A 404 error will be shown.',
        methods: ['GET', 'POST', 'PATCH', 'PUT', "DELETE"],
        responses: [
            new Doc\Response(
                schema: null,
                description: 'Never returned',
                status_code: 200,
            ),
            new Doc\Response(
                schema: null,
                description: 'No route found for the requested path',
                status_code: 404,
            ),
        ]
    )]
    public function defaultRoute(Request $request): Response
    {
        return self::getNotFoundErrorResponse();
    }

    #[Route(path: '/{req}', methods: ['OPTIONS'], requirements: ['req' => '.*'], priority: -1, security_level: Route::SECURITY_NONE)]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'A global route that enables the OPTIONS method on all endpoints. This responds with an Accept header indicating which methods are allowed.',
        methods: ['OPTIONS']
    )]
    public function defaultOptionsRoute(Request $request): Response
    {
        $authenticated = Session::getLoginUserID() !== false;
        $allowed_methods = $authenticated ? $this->getAllowedMethodsForMatchedRoute($request) : ['GET', 'POST', 'PATCH', 'PUT', "DELETE"];
        if (count($allowed_methods) === 0) {
            return self::getNotFoundErrorResponse();
        }
        $response_headers = [];
        if ($authenticated) {
            $response_headers['Allow'] = $allowed_methods;
        }
        if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
            $response_headers['Access-Control-Allow-Methods'] = $allowed_methods;
        }
        if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
            $response_headers['Access-Control-Allow-Headers'] = [
                'Content-Type', 'Authorization', 'Origin', 'Accept',
                'GLPI-API-Version', 'GLPI-Profile', 'GLPI-Entity', 'GLPI-Entity-Recursive',
                'X-Debug-Mode', 'X-Requested-With', 'Accept-Language', 'Accept-Encoding', 'User-Agent',
                'If-Modified-Since', 'If-Unmodified-Since',
            ];
            if (Environment::get()->shouldEnableExtraDevAndDebugTools()) {
                $response_headers['Access-Control-Allow-Headers'][] = 'XDEBUG_TRIGGER';
            }
        }
        // Cache preflight responses for 10 minutes
        $response_headers['Access-Control-Max-Age'] = '600';
        return new JSONResponse(null, 204, $response_headers);
    }

    #[Route(path: '/session', methods: ['GET'], tags: ['Session'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Get information about the session',
        responses: [
            new Doc\Response(
                schema: new Doc\SchemaReference('Session'),
                description: 'The session information'
            ),
        ]
    )]
    public function getSession(Request $request): Response
    {
        /** @var array{name: string, default: mixed}[] $allowed_keys_mapping */
        $allowed_keys_mapping = [
            'glpi_currenttime' => [
                'name' => 'current_time',
                'default' => '',
            ],
            'glpiID' => [
                'name' => 'user_id',
                'default' => -1,
            ],
            'glpi_use_mode' => [
                'name' => 'use_mode',
                'default' => Session::NORMAL_MODE,
            ],
            'glpifriendlyname' => [
                'name' => 'friendly_name',
                'default' => '',
            ],
            'glpiname' => [
                'name' => 'name',
                'default' => '',
            ],
            'glpirealname' => [
                'name' => 'real_name',
                'default' => '',
            ],
            'glpifirstname' => [
                'name' => 'first_name',
                'default' => '',
            ],
            'glpidefault_entity' => [
                'name' => 'default_entity',
                'default' => -1,
            ],
            'glpiprofiles' => [
                'name' => 'profiles',
                'default' => [],
            ],
            'glpiactiveentities' => [
                'name' => 'active_entities',
                'default' => [],
            ],
            'glpigroups' => [
                'name' => 'groups',
                'default' => [],
            ],
        ];
        $session = [];
        foreach ($allowed_keys_mapping as $key => $new_key) {
            $session[$new_key['name']] = $_SESSION[$key] ?? $new_key['default'];
        }
        // Convert current_time YYYY-MM-DD HH-mm-ss to RFC3339 datetime
        $session['current_time'] = date(DATE_RFC3339, strtotime($session['current_time']));
        $active_profile = $_SESSION['glpiactiveprofile'];

        $default_ticket_status = array_reduce(array_keys(Ticket::getAllStatusArray()), static function ($acc, $status) {
            $acc[$status] = array_reduce(array_keys(Ticket::getAllStatusArray()), static function ($acc2, $target_status) {
                $acc2[$target_status] = true;
                return $acc2;
            }, []);
            return $acc;
        }, []);
        $ticket_status = array_map(static fn($transitions) => array_map(static fn($allowed) => $allowed === 1, $transitions), $active_profile['ticket_status'] ?? []);

        $default_change_status = array_reduce(array_keys(Change::getAllStatusArray()), static function ($acc, $status) {
            $acc[$status] = array_reduce(array_keys(Change::getAllStatusArray()), static function ($acc2, $target_status) {
                $acc2[$target_status] = true;
                return $acc2;
            }, []);
            return $acc;
        }, []);
        $change_status = array_map(static fn($transitions) => array_map(static fn($allowed) => $allowed === 1, $transitions), $active_profile['change_status'] ?? []);

        $default_problem_status = array_reduce(array_keys(Problem::getAllStatusArray()), static function ($acc, $status) {
            $acc[$status] = array_reduce(array_keys(Problem::getAllStatusArray()), static function ($acc2, $target_status) {
                $acc2[$target_status] = true;
                return $acc2;
            }, []);
            return $acc;
        }, []);
        $problem_status = array_map(static fn($transitions) => array_map(static fn($allowed) => $allowed === 1, $transitions), $active_profile['problem_status'] ?? []);

        $session['active_profile'] = [
            'id' => $active_profile['id'],
            'name' => $active_profile['name'],
            'interface' => $active_profile['interface'],
            'ticket_status' => json_encode(array_replace_recursive($default_ticket_status, $ticket_status)),
            'change_status' => json_encode(array_replace_recursive($default_change_status, $change_status)),
            'problem_status' => json_encode(array_replace_recursive($default_problem_status, $problem_status)),
        ];

        if (version_compare($this->getAPIVersion($request), '2.2', '>=')) {
            $all_right_names = array_keys(ProfileRight::getAllPossibleRights());
            foreach ($active_profile as $key => $value) {
                if (in_array($key, $all_right_names, true)) {
                    $session['active_profile']['rights'][$key] = (int) $value;
                } else {
                    $session['active_profile']['rights'][$key] = 0;
                }
            }
        }

        if (version_compare($this->getAPIVersion($request), '2.3', '>=')) {
            $session['active_profile']['helpdesk_hardware'] = $active_profile['helpdesk_hardware'] ?? 0;
            $session['active_profile']['helpdesk_item_type'] = json_encode($active_profile['helpdesk_item_type'] ?? []);
            $session['active_profile']['managed_domainrecordtypes'] = json_encode($active_profile['managed_domainrecordtypes'] ?? []);
        }

        $session['active_entity'] = [
            'id' => $_SESSION['glpiactive_entity'],
            'short_name' => $_SESSION['glpiactive_entity_shortname'],
            'complete_name' => $_SESSION['glpiactive_entity_name'],
            'recursive' => $_SESSION['glpiactive_entity_recursive'],
        ];
        return new JSONResponse($session);
    }

    #[Route(path: '/authorize', methods: ['GET', 'POST'], security_level: Route::SECURITY_NONE, tags: ['Session'], middlewares: [CookieAuthMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(description: 'Authorize the API client using the authorization code grant type.')]
    public function authorize(Request $request): Response
    {
        global $CFG_GLPI;
        try {
            $auth_request = Server::getAuthorizationServer()->validateAuthorizationRequest($request);

            $user_id = Session::getLoginUserID();
            if ($user_id === false) {
                // Redirect to login page
                $redirect_params = [
                    'scope'         => implode(' ', array_map(static fn($s) => $s->getIdentifier(), $auth_request->getScopes())),
                    'client_id'     => $auth_request->getClient()->getIdentifier(),
                    'response_type' => 'code',
                    'redirect_uri'  => $auth_request->getRedirectUri(),
                ];
                if ($auth_request->getCodeChallenge() !== null) {
                    $redirect_params['code_challenge'] = $auth_request->getCodeChallenge();
                    $redirect_params['code_challenge_method'] = $auth_request->getCodeChallengeMethod();
                }
                if ($auth_request->getState() !== null) {
                    $redirect_params['state'] = $auth_request->getState();
                }
                $redirect_uri = $CFG_GLPI['url_base']
                    . '/api.php/v2'
                    . $this->getAPIPathForRouteFunction(self::class, 'authorize')
                    . '?'
                    . http_build_query($redirect_params);
                return new Response(302, ['Location' => $CFG_GLPI['url_base'] . '/?redirect=' . rawurlencode($redirect_uri)]);
            }
            $user = new \Glpi\OAuth\User();
            $user->setIdentifier($user_id);
            $auth_request->setUser($user);
            if (!$request->hasParameter('accept') && !$request->hasParameter('deny')) {
                // Display the authorization page
                $glpi_user = new User();
                $glpi_user->getFromDB($user_id);
                $authorize_form = TemplateRenderer::getInstance()->render('pages/oauth/authorize.html.twig', [
                    'auth_request' => $auth_request,
                    'scopes' => $auth_request->getScopes(),
                    'client' => $auth_request->getClient(),
                    'user' => $glpi_user,
                ]);
                return new Response(200, ['Content-Type' => 'text/html'], $authorize_form);
            }

            $auth_request->setAuthorizationApproved($request->hasParameter('accept'));
            /** @var Response $response */
            $response = Server::getAuthorizationServer()->completeAuthorizationRequest($auth_request, new Response());
            return $response;
        } catch (OAuthServerException $exception) {
            return $exception->generateHttpResponse(new Response()); // @phpstan-ignore return.type (Response vs ResponseInterface)
        } catch (Throwable $exception) {
            ErrorHandler::logCaughtException($exception);
            return new JSONResponse(null, 500);
        }
    }

    #[Route(path: '/token', methods: ['POST'], security_level: Route::SECURITY_NONE, tags: ['Session'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(description: 'Get an OAuth 2.0 token')]
    public function token(Request $request): Response
    {
        try {
            /** @var JSONResponse $response */
            $response = Server::getAuthorizationServer()->respondToAccessTokenRequest($request, new JSONResponse());
            return $response;
        } catch (OAuthServerException $exception) {
            return $exception->generateHttpResponse(new JSONResponse()); // @phpstan-ignore return.type (Response vs ResponseInterface)
        } catch (Throwable $exception) {
            ErrorHandler::logCaughtException($exception);
            return new JSONResponse(null, 500);
        }
    }

    #[Route(path: '/swagger-oauth-redirect', methods: ['GET'], security_level: Route::SECURITY_NONE, tags: ['Session'])]
    #[RouteVersion(introduced: '2.0')]
    public function swaggerOAuthRedirect(Request $request): Response
    {
        $content = file_get_contents(GLPI_ROOT . '/public/lib/swagger-ui-dist/oauth2-redirect.html');
        return new Response(200, ['Content-Type' => 'text/html'], $content);
    }

    #[Route(path: '/status', methods: ['GET'], tags: ['Status'], scopes: ['status'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(description: 'Get a list of all GLPI system status checker services.')]
    public function status(Request $request): Response
    {
        $services = array_keys(StatusChecker::getServices());
        $data = [
            'all' => [
                'href' => '/status/all',
            ],
        ];
        foreach ($services as $service) {
            $data[$service] = [
                'href' => '/status/' . $service,
            ];
        }
        return new JSONResponse($data);
    }

    #[Route(path: '/status/all', methods: ['GET'], security_level: Route::SECURITY_NONE, tags: ['Status'], scopes: ['status'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Get the the status of all GLPI system status checker services',
        responses: [
            new Doc\Response(
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_ARRAY,
                    items: new Doc\Schema(
                        type: Doc\Schema::TYPE_OBJECT,
                        properties: [
                            'status' => new Doc\Schema(
                                type: Doc\Schema::TYPE_STRING,
                                enum: [StatusChecker::STATUS_OK, StatusChecker::STATUS_WARNING, StatusChecker::STATUS_PROBLEM, StatusChecker::STATUS_NO_DATA],
                            ),
                        ],
                    )
                )
            ),
        ]
    )]
    public function statusAllServices(Request $request): Response
    {
        $show_all = Session::haveRight('config', READ);
        $data = StatusChecker::getServiceStatus(null, !$show_all);
        return new JSONResponse($data);
    }

    #[Route(path: '/status/{service}', methods: ['GET'], requirements: [
        'service' => '[a-zA-Z0-9_]+',
    ], priority: 9, tags: ['Status'], scopes: ['status'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Get the status of a GLPI system status checker service. Use "all" as the service to get the full system status.',
        responses: [
            new Doc\Response(
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_OBJECT,
                    properties: [
                        'status' => new Doc\Schema(
                            type: Doc\Schema::TYPE_STRING,
                            enum: [StatusChecker::STATUS_OK, StatusChecker::STATUS_WARNING, StatusChecker::STATUS_PROBLEM, StatusChecker::STATUS_NO_DATA]
                        ),
                    ],
                )
            ),
        ]
    )]
    public function statusByService(Request $request): Response
    {
        $show_all = Session::haveRight('config', READ);
        $service = $request->getAttribute('service');
        $service = strtolower($service);

        $data = StatusChecker::getServiceStatus($service, !$show_all);
        return new JSONResponse($data);
    }

    #[Route(path: '/Transfer', methods: ['POST'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Transfer one or more items to another entity',
        parameters: [
            new Doc\Parameter(
                name: '_',
                schema: new Doc\SchemaReference('EntityTransferRecord[]'),
                location: Doc\Parameter::LOCATION_BODY,
            ),
        ]
    )]
    public function transferEntity(Request $request): Response
    {
        if (!Session::haveRight(Transfer::$rightname, READ)) {
            return self::getAccessDeniedErrorResponse();
        }
        $params = $request->getParameters();
        $transfer = new Transfer();

        $transfer_records = array_filter($params, static fn($param)
            // must have itemtype, items_id and entity keys
            => is_array($param) && isset($param['itemtype'], $param['items_id'], $param['entity']));
        $original_record_count = count($transfer_records);
        // Filter out any records that would transfer to an entity the user doesn't have access to
        $transfer_records = array_filter($transfer_records, static fn($record) => Session::haveAccessToEntity((int) $record['entity']));
        $is_partial_transfer = $original_record_count !== count($transfer_records);

        $controllers = Router::getInstance()->getControllers();
        $schema_mappings = [];
        foreach ($controllers as $controller) {
            $schemas = $controller::getKnownSchemas($this->getAPIVersion($request));
            foreach ($schemas as $schema_name => $schema) {
                if (isset($schema['x-itemtype'])) {
                    $schema_mappings[$schema_name] = $schema['x-itemtype'];
                }
            }
        }

        $transfers_by_entity = [];
        foreach ($transfer_records as $record) {
            $entity = (int) $record['entity'];
            $itemtype = $schema_mappings[$record['itemtype']] ?? $record['itemtype'];
            $items_id = (int) $record['items_id'];
            $options = $record['options'] ?? [];

            try {
                $options_hash = md5(json_encode($options, JSON_THROW_ON_ERROR));
            } catch (JsonException) {
                $options_hash = mt_rand();
            }

            // Group transfers by entity and options hash
            if (!isset($transfers_by_entity[$entity])) {
                $transfers_by_entity[$entity] = [];
            }
            if (!isset($transfers_by_entity[$entity][$options_hash])) {
                $transfers_by_entity[$entity][$options_hash] = [
                    'options' => $options,
                    'items' => [],
                ];
            }
            if (!isset($transfers_by_entity[$entity][$options_hash]['items'][$itemtype])) {
                $transfers_by_entity[$entity][$options_hash]['items'][$itemtype] = [];
            }
            $transfers_by_entity[$entity][$options_hash]['items'][$itemtype][] = $items_id;
        }

        foreach ($transfers_by_entity as $entity => $records) {
            foreach ($records as $opt_group) {
                $transfer->moveItems($opt_group['items'], $entity, $opt_group['options']);
            }
        }

        return new JSONResponse(null, $is_partial_transfer ? 202 : 200);
    }

    #[Route(path: '/Session/EntityTree', methods: ['GET'], tags: ['Session'])]
    #[RouteVersion(introduced: '2.2')]
    #[Doc\Route(
        description: 'Get the entity tree for the current session, with the active entity selected and its ancestors expanded.',
    )]
    public function getSessionEntityTree(Request $request): JSONResponse
    {
        $ancestors = getAncestorsOf('glpi_entities', $_SESSION['glpiactive_entity']);
        $entitiestree = [];
        foreach ($_SESSION['glpiactiveprofile']['entities'] as $default_entity) {
            $default_entity_id = $default_entity['id'];
            $entitytree = $default_entity['is_recursive'] ? Entity::getEntityTree($default_entity_id) : [$default_entity['id'] => $default_entity];

            $adapt_tree = static function (&$entities) use (&$adapt_tree) {
                foreach ($entities as $entities_id => &$entity) {
                    $entity['key'] = $entities_id;
                    $entity['label'] = $entity['name'];
                    $entity['tree'] ??= [];
                    $entity['children'] = array_values($adapt_tree($entity['tree']));
                    unset($entity['name'], $entity['tree']);
                }
                unset($entity);
                return $entities;
            };
            $adapt_tree($entitytree);

            $entitiestree = array_merge($entitiestree, $entitytree);
        }
        $select_tree = static function (&$entities) use (&$select_tree, $ancestors) {
            foreach ($entities as &$entity) {
                if (isset($ancestors[$entity['key']])) {
                    $entity['expanded'] = 'true';
                }
                if ($entity['key'] == $_SESSION['glpiactive_entity']) {
                    $entity['selected'] = 'true';
                }
                if (isset($entity['children'])) {
                    $select_tree($entity['children']);
                }
            }
        };
        $select_tree($entitiestree);
        return new JSONResponse($entitiestree);
    }

    #[Route(path: '/Session/Settings', methods: ['GET'], tags: ['Session'])]
    #[RouteVersion(introduced: '2.4')]
    #[Doc\Route(
        description: 'Get the display and input settings that apply to the current user',
        responses: [
            new Doc\Response(
                schema: new Doc\SchemaReference('SessionSettings'),
                description: 'The settings of the session'
            ),
        ]
    )]
    public function getSessionSettings(Request $request): Response
    {
        global $CFG_GLPI;

        $user = User::getById($this->getMyUserID());
        if (!$user instanceof User) {
            return self::getNotFoundErrorResponse();
        }
        $user->computePreferences();
        $preferences = $user->fields;

        return new JSONResponse([
            'glpi_version' => GLPI_VERSION,
            'language' => $preferences['language'],
            'timezone' => self::getEffectiveTimezone($preferences['timezone'] ?? null),
            'date_format' => (int) $preferences['date_format'],
            'number_format' => (int) $preferences['number_format'],
            'decimal_number' => (int) $CFG_GLPI['decimal_number'],
            'name_format' => (int) $preferences['names_format'],
            'timeline_order' => $preferences['timeline_order'],
            'timeline_date_format' => (int) $preferences['timeline_date_format'],
            'private_followups_by_default' => (bool) $preferences['followup_private'],
            'private_tasks_by_default' => (bool) $preferences['task_private'],
            'default_task_state' => (int) $preferences['task_state'],
            'default_task_state_planned' => (int) $preferences['planned_task_state'],
            'default_requesttype' => self::getDropdownReference(RequestType::class, (int) $preferences['default_requesttypes_id']),
            'set_default_requester' => (bool) $preferences['set_default_requester'],
            'set_default_tech' => (bool) $preferences['set_default_tech'],
            'priority_colors' => self::getPriorityColors($preferences),
            'duedate' => [
                'color_ok' => $preferences['duedateok_color'] ?: null,
                'warning' => self::getDueDateState($preferences, 'warning'),
                'critical' => self::getDueDateState($preferences, 'critical'),
            ],
            'urgency_levels' => self::getEnabledLevels((int) $CFG_GLPI['urgency_mask']),
            'impact_levels' => self::getEnabledLevels((int) $CFG_GLPI['impact_mask']),
            'priority_matrix' => self::getPriorityMatrix(),
            'planning_step' => (int) $CFG_GLPI['time_step'],
            'planning_begin' => $CFG_GLPI['planning_begin'],
            'planning_end' => $CFG_GLPI['planning_end'],
            'planning_work_days' => array_map(intval(...), array_values($CFG_GLPI['planning_work_days'])),
            'document_max_size' => (int) ($CFG_GLPI['document_max_size'] * 1024 * 1024),
            'document_allowed_types' => self::getUploadableDocumentTypes(),
            'documentcategories_id_forticket' => self::getDropdownReference(DocumentCategory::class, (int) $CFG_GLPI['documentcategories_id_forticket']),
        ]);
    }

    private static function getEffectiveTimezone(?string $timezone): ?string
    {
        global $DB;

        // An unset timezone may be stored as an empty string, '0' or 'null'
        return $DB->use_timezones && !empty($timezone) && strtolower($timezone) !== 'null' ? $timezone : null;
    }

    /**
     * @param class-string<CommonDropdown> $itemtype
     * @return array{id: int, name: string}|null
     */
    private static function getDropdownReference(string $itemtype, int $items_id): ?array
    {
        $item = $itemtype::getById($items_id);

        return $item instanceof CommonDropdown
            ? ['id' => $items_id, 'name' => $item->fields['name']]
            : null;
    }

    /**
     * @param array<string, mixed> $preferences
     * @return array<int, string|null>
     */
    private static function getPriorityColors(array $preferences): array
    {
        $colors = [];
        foreach (range(1, 6) as $priority) {
            $colors[$priority] = $preferences["priority_$priority"] ?: null;
        }
        return $colors;
    }

    /**
     * @param array<string, mixed> $preferences
     * @return array{color: string|null, threshold: int, unit: string}
     */
    private static function getDueDateState(array $preferences, string $state): array
    {
        return [
            'color' => $preferences["duedate{$state}_color"] ?: null,
            'threshold' => (int) $preferences["duedate{$state}_less"],
            'unit' => $preferences["duedate{$state}_unit"],
        ];
    }

    /**
     * @return list<int>
     */
    private static function getEnabledLevels(int $mask): array
    {
        // GLPI always offers the medium level, whatever the mask
        return array_values(array_filter(
            range(1, 5),
            static fn(int $level): bool => $level === 3 || ($mask & (1 << $level)) > 0
        ));
    }

    /**
     * @return array<int, array<int, int>>
     */
    private static function getPriorityMatrix(): array
    {
        $matrix = [];
        foreach (range(1, 5) as $urgency) {
            foreach (range(1, 5) as $impact) {
                $matrix[$urgency][$impact] = (int) Ticket::computePriority($urgency, $impact);
            }
        }
        return $matrix;
    }

    /**
     * @return list<array{extension: string|null, mime: string|null}>
     */
    private static function getUploadableDocumentTypes(): array
    {
        global $DB;

        $types = [];
        $iterator = $DB->request([
            'SELECT' => ['ext', 'mime'],
            'FROM'   => DocumentType::getTable(),
            'WHERE'  => ['is_uploadable' => 1],
            'ORDER'  => ['ext', 'id'],
        ]);
        foreach ($iterator as $row) {
            // Extensions between slashes are regular expressions, which the API does not support
            $is_pattern = str_starts_with((string) $row['ext'], '/');
            $extension = $is_pattern ? null : (strtolower((string) $row['ext']) ?: null);
            $mime = strtolower((string) $row['mime']) ?: null;
            if ($extension !== null || $mime !== null) {
                $types[] = ['extension' => $extension, 'mime' => $mime];
            }
        }
        return $types;
    }

    #[Route(path: '/locales', methods: ['GET'], tags: ['Localization'])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\Route(
        description: 'Get the localization strings',
        parameters: [
            new Doc\Parameter(
                name: 'domain',
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_STRING
                ),
                location: Doc\Parameter::LOCATION_QUERY,
            ),
        ]
    )]
    public function getLocales(Request $request): Response
    {
        global $TRANSLATE, $CFG_GLPI;

        $messages = $TRANSLATE->getAllMessages($_GET['domain']);
        if (!($messages instanceof TextDomain)) {
            // No TextDomain found means that there is no translations for given domain.
            // It is mostly related to plugins that does not provide any translations.
            $default_response = [
                '' => [
                    'language'     => $TRANSLATE->getLocale(),
                    'plural-forms' => 'nplurals=2; plural=(n != 1);',
                ],
            ];
            return new JSONResponse($default_response);
        }

        // Extract headers from main po file
        $po_file = GLPI_ROOT . '/locales/' . preg_replace(
            '/\.mo$/',
            '.po',
            $CFG_GLPI['languages'][$_SESSION['glpilanguage']][1]
        );
        $po_file_handle = fopen(
            $po_file,
            'rb'
        );

        $in_headers = false;
        $headers = [];
        $header_keys = ['language', 'plural-forms'];
        while (false !== ($line = fgets($po_file_handle))) {
            if (preg_match('/^msgid\s+""\s*$/', $line)) {
                $in_headers = true;
                continue;
            }
            if ($in_headers && preg_match('/^msgid\s+".*"\s*$/', $line)) {
                break; // new msgid = end of headers parsing
            }
            $header = [];
            if ($in_headers && preg_match('/^"(?P<name>[a-z-]+):\s*(?P<value>.*)\\\n"\s*$/i', $line, $header)) {
                $header_name = strtolower($header['name']);
                $header_value = $header['value'];
                if (in_array($header_name, $header_keys)) {
                    $headers[$header_name] = $header_value;
                }
            }
        }
        fclose($po_file_handle);

        // Output messages and headers
        $messages[''] = $headers;
        $messages->ksort();
        return new JSONResponse((array) $messages);
    }
}
