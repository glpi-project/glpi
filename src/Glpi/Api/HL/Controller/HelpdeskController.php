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

namespace Glpi\Api\HL\Controller;

use Entity;
use Glpi\Api\HL\Doc as Doc;
use Glpi\Api\HL\Middleware\ResultFormatterMiddleware;
use Glpi\Api\HL\Route;
use Glpi\Api\HL\Router;
use Glpi\Api\HL\RouteVersion;
use Glpi\Form\AccessControl\FormAccessControlManager;
use Glpi\Form\AccessControl\FormAccessParameters;
use Glpi\Form\ApiFormSession;
use Glpi\Form\Category;
use Glpi\Form\Form;
use Glpi\Form\ServiceCatalog\ItemRequest;
use Glpi\Form\ServiceCatalog\Provider\CategoryProvider;
use Glpi\Form\ServiceCatalog\Provider\KnowbaseItemProvider;
use Glpi\Form\ServiceCatalog\ServiceCatalogItemInterface;
use Glpi\Form\ServiceCatalog\ServiceCatalogManager;
use Glpi\Helpdesk\Tile\ExternalPageTile;
use Glpi\Helpdesk\Tile\FormTile;
use Glpi\Helpdesk\Tile\GlpiPageTile;
use Glpi\Helpdesk\Tile\TilesManager;
use Glpi\Http\JSONResponse;
use Glpi\Http\Request;
use Glpi\Http\Response;
use Glpi\RichText\RichText;
use Glpi\UI\IllustrationManager;
use GraphQL\Type\Definition\ResolveInfo;
use Session;
use stdClass;

use function Safe\file_get_contents;
use function Safe\mime_content_type;

#[Route(path: '/Helpdesk', priority: 1, tags: ['Helpdesk'])]
final class HelpdeskController extends AbstractController
{
    private const TYPE_FORM = 'form';
    private const TYPE_CATEGORY = 'category';
    private const TYPE_OTHER = 'other';

    private const CATALOG_ITEMS_PER_PAGE = 50;

    private const ILLUSTRATION_MAX_AGE = DAY_TIMESTAMP;

    protected static function getRawKnownSchemas(): array
    {
        $id_schema = [
            'type' => Doc\Schema::TYPE_INTEGER,
            'format' => Doc\Schema::FORMAT_INTEGER_INT64,
            'readOnly' => true,
        ];
        $item_properties = [
            'id' => $id_schema,
            'title' => ['type' => Doc\Schema::TYPE_STRING, 'readOnly' => true],
            'description' => [
                'type' => Doc\Schema::TYPE_STRING,
                'description' => 'Plain text description',
                'readOnly' => true,
            ],
            'icon_url' => [
                'type' => Doc\Schema::TYPE_STRING,
                'description' => 'Path of the icon, relative to the API root',
                'readOnly' => true,
            ],
            'form_id' => $id_schema + ['description' => 'Form to open, for the "form" type only'],
        ];
        $category_schema = [
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => $id_schema,
                'name' => ['type' => Doc\Schema::TYPE_STRING, 'readOnly' => true],
            ],
        ];

        return [
            'GLPIPageTile' => [
                'type' => Doc\Schema::TYPE_OBJECT,
                'x-version-introduced' => '2.4.0',
                'x-graphql-resolver' => null,
                'x-itemtype' => GlpiPageTile::class,
                'properties' => [
                    '_tile_type' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'enum' => ['GLPIPageTile'],
                    ],
                    'id' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'readOnly' => true,
                    ],
                    'title' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                    'description' => ['type' => Doc\Schema::TYPE_STRING],
                    'illustration' => ['type' => Doc\Schema::TYPE_STRING],
                    'weight' => ['type' => Doc\Schema::TYPE_INTEGER],
                    'page' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'maxLength' => 255,
                        'enum' => [
                            GlpiPageTile::PAGE_SERVICE_CATALOG, GlpiPageTile::PAGE_FAQ, GlpiPageTile::PAGE_RESERVATION,
                            GlpiPageTile::PAGE_APPROVAL, GlpiPageTile::PAGE_ALL_TICKETS,
                        ],
                    ],
                ],
            ],
            'ExternalPageTile' => [
                'type' => Doc\Schema::TYPE_OBJECT,
                'x-version-introduced' => '2.4.0',
                'x-graphql-resolver' => null,
                'x-itemtype' => ExternalPageTile::class,
                'properties' => [
                    '_tile_type' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'enum' => ['ExternalPageTile'],
                    ],
                    'id' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'readOnly' => true,
                    ],
                    'title' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                    'description' => ['type' => Doc\Schema::TYPE_STRING],
                    'illustration' => ['type' => Doc\Schema::TYPE_STRING],
                    'weight' => ['type' => Doc\Schema::TYPE_INTEGER],
                    'url' => ['type' => Doc\Schema::TYPE_STRING],
                ],
            ],
            'FormTile' => [
                'type' => Doc\Schema::TYPE_OBJECT,
                'x-version-introduced' => '2.4.0',
                'x-graphql-resolver' => null,
                'x-itemtype' => FormTile::class,
                'properties' => [
                    '_tile_type' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'enum' => ['FormTile'],
                    ],
                    'id' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'readOnly' => true,
                    ],
                    'title' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                    'description' => ['type' => Doc\Schema::TYPE_STRING],
                    'illustration' => ['type' => Doc\Schema::TYPE_STRING],
                    'weight' => ['type' => Doc\Schema::TYPE_INTEGER],
                    'form' => self::getDropdownTypeSchema(Form::class),
                ],
            ],
            'HelpdeskTilesInfo' => [
                'type' => Doc\Schema::TYPE_OBJECT,
                'x-version-introduced' => '2.4.0',
                'readOnly' => true,
                'x-graphql-resolver' => [self::class, 'graphQLResolveHelpdeskTilesInfo'],
                'x-singleton' => true,
                'properties' => [
                    'helpdesk_home_title' => ['type' => Doc\Schema::TYPE_STRING],
                    'helpdesk_home_search_enabled' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                    'tiles' => [
                        'type' => Doc\Schema::TYPE_ARRAY,
                        'items' => [
                            'type' => Doc\Schema::TYPE_OBJECT,
                            'anyOf' => ['GLPIPageTile', 'ExternalPageTile', 'FormTile'],
                            'discriminator' => [
                                'propertyName' => '_tile_type',
                                'mapping' => [
                                    'GLPIPageTile' => 'GLPIPageTile',
                                    'ExternalPageTile' => 'ExternalPageTile',
                                    'FormTile' => 'FormTile',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'ServiceCatalogPage' => [
                'x-version-introduced' => '2.4.0',
                'type' => Doc\Schema::TYPE_OBJECT,
                'properties' => [
                    'total' => ['type' => Doc\Schema::TYPE_INTEGER, 'readOnly' => true],
                    'page' => ['type' => Doc\Schema::TYPE_INTEGER, 'readOnly' => true],
                    'items_per_page' => ['type' => Doc\Schema::TYPE_INTEGER, 'readOnly' => true],
                    'path' => [
                        'type' => Doc\Schema::TYPE_ARRAY,
                        'description' => 'Categories from the root to the requested one',
                        'items' => $category_schema,
                    ],
                    'items' => [
                        'type' => Doc\Schema::TYPE_ARRAY,
                        'items' => [
                            'type' => Doc\Schema::TYPE_OBJECT,
                            'properties' => $item_properties + [
                                'type' => [
                                    'type' => Doc\Schema::TYPE_STRING,
                                    'enum' => [self::TYPE_FORM, self::TYPE_CATEGORY, self::TYPE_OTHER],
                                    'readOnly' => true,
                                ],
                                'category_id' => $id_schema + ['description' => 'Category to browse, for the "category" type only'],
                            ],
                        ],
                    ],
                ],
            ],
            'HelpdeskFormSession' => [
                'x-version-introduced' => '2.4.0',
                'type' => Doc\Schema::TYPE_OBJECT,
                'properties' => [
                    'path' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'description' => 'Page to open in the embedded browser, relative to the GLPI root',
                        'readOnly' => true,
                    ],
                    'header' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'description' => 'Name of the HTTP header that must hold the code',
                        'readOnly' => true,
                    ],
                    'code' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'description' => 'Single use code',
                        'readOnly' => true,
                    ],
                    'expires_in' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'description' => 'Lifetime of the code, in seconds',
                        'readOnly' => true,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function getTilesForCurrentSession(): array
    {
        $session_info = Session::getCurrentSessionInfo();
        if ($session_info === null) {
            return [];
        }
        $tiles = (TilesManager::getInstance())->getVisibleTilesForSession($session_info);
        $tiles_info = [];
        foreach ($tiles as $tile) {
            $tile_info = [
                'id' => $tile->getID(),
                'title' => $tile->getTitle(),
                'description' => $tile->getDescription(),
                'illustration' => $tile->getIllustration(),
                'weight' => $tile->getWeight(),
            ];
            if ($tile instanceof GlpiPageTile) {
                $tile_info['_tile_type'] = 'GLPIPageTile';
                $tile_info['page'] = $tile->getPage();
            } elseif ($tile instanceof ExternalPageTile) {
                $tile_info['_tile_type'] = 'ExternalPageTile';
                $tile_info['url'] = $tile->getTileUrl();
            } elseif ($tile instanceof FormTile) {
                $tile_info['_tile_type'] = 'FormTile';
                $tile_info['form'] = [
                    'id' => $tile->getForm()->getID(),
                    'name' => $tile->getForm()->getName(),
                ];
            }
            $tiles_info[] = $tile_info;
        }
        return $tiles_info;
    }

    /**
     * @return array{helpdesk_home_title?: string, helpdesk_home_search_enabled?: bool, tiles?: list<array<string, mixed>>}
     */
    private static function getHelpdeskTilesInfoForCurrentUser(bool $include_tiles = true): array
    {
        $session_info = Session::getCurrentSessionInfo();
        if ($session_info === null) {
            return [];
        }
        $entity = Entity::getById($session_info->getCurrentEntityId());
        if ($entity === false) {
            return [];
        }
        $info = [
            'helpdesk_home_title' => $entity->getHelpdeskHomeTitle(),
            'helpdesk_home_search_enabled' => $entity->isHelpdeskSearchBarEnabled(),
        ];
        if ($include_tiles) {
            $info['tiles'] = self::getTilesForCurrentSession();
        }
        return $info;
    }

    /**
     * @param mixed $source
     * @param array<string, mixed> $args
     * @param stdClass $context
     * @param ResolveInfo $info
     * @return mixed
     */
    public static function graphQLResolveHelpdeskTilesInfo(mixed $source, array $args, stdClass $context, ResolveInfo $info): mixed
    {
        if ($context->fullyResolved ?? false) {
            return $source[$info->fieldName];
        }
        $fields = $info->getFieldSelection();
        $tiles_info = self::getHelpdeskTilesInfoForCurrentUser(include_tiles: array_key_exists('tiles', $fields));
        $context->fullyResolved = true;
        return $tiles_info;
    }

    #[Route(path: '/TilesInfo/My', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4')]
    #[Doc\GetRoute(
        schema_name: 'HelpdeskTilesInfo',
        description: 'Get the helpdesk tiles information for the current user.',
    )]
    public function getServiceCatalog(Request $request): Response
    {
        return new JSONResponse(self::getHelpdeskTilesInfoForCurrentUser());
    }

    #[Route(path: '/Catalog/My', methods: ['GET'])]
    #[RouteVersion(introduced: '2.4')]
    #[Doc\Route(
        description: 'List one level of the service catalog: the categories and the forms available to the current user',
        parameters: [
            new Doc\Parameter(
                name: 'category',
                schema: new Doc\Schema(Doc\Schema::TYPE_INTEGER),
                description: 'Category to browse, the root of the catalog by default',
                location: Doc\Parameter::LOCATION_QUERY,
            ),
            new Doc\Parameter(
                name: 'page',
                schema: new Doc\Schema(Doc\Schema::TYPE_INTEGER),
                description: 'Page number, starting at 1',
                location: Doc\Parameter::LOCATION_QUERY,
            ),
        ],
        responses: [
            new Doc\Response(schema: new Doc\SchemaReference('ServiceCatalogPage')),
        ]
    )]
    public function getCatalog(Request $request): Response
    {
        $session_info = Session::getCurrentSessionInfo();
        if ($session_info === null || !$this->isRequestedContextActive($request)) {
            return self::getAccessDeniedErrorResponse();
        }

        $entity = Entity::getById($session_info->getCurrentEntityId());
        if (
            !$entity instanceof Entity
            || !$entity->isServiceCatalogEnabled()
        ) {
            return self::getAccessDeniedErrorResponse();
        }

        $categories_id = (int) ($request->getParameters()['category'] ?? 0);
        if ($categories_id !== 0 && !Category::getById($categories_id)) {
            return self::getNotFoundErrorResponse();
        }

        $item_request = new ItemRequest(
            access_parameters: new FormAccessParameters(session_info: $session_info),
            category_id: $categories_id,
            page: min(
                intdiv(PHP_INT_MAX, self::CATALOG_ITEMS_PER_PAGE),
                max(1, (int) ($request->getParameters()['page'] ?? 1))
            ),
            items_per_page: self::CATALOG_ITEMS_PER_PAGE,
            sort_strategy: $entity->getServiceCatalogDefaultSortStrategy(),
            excluded_providers: [KnowbaseItemProvider::class],
        );
        $result = ServiceCatalogManager::getInstance()->getItems($item_request);
        if ($categories_id !== 0 && $result['total'] === 0) {
            // Do not disclose the name of a category that has nothing to offer to the user.
            return self::getNotFoundErrorResponse();
        }

        return new JSONResponse([
            'total'          => $result['total'],
            'page'           => $item_request->page,
            'items_per_page' => $item_request->items_per_page,
            'path'           => (new CategoryProvider())->getAncestors($item_request),
            'items'          => array_map($this->formatCatalogItem(...), array_values($result['items'])),
        ]);
    }

    #[Route(path: '/Illustration/{illustration}', methods: ['GET'], requirements: [
        'illustration' => '[\w:.\-]+',
    ])]
    #[RouteVersion(introduced: '2.4')]
    #[Doc\Route(
        description: 'Get the icon of a tile or of a service catalog item',
        responses: [
            new Doc\Response(
                schema: new Doc\Schema(type: Doc\Schema::TYPE_STRING, format: Doc\Schema::FORMAT_STRING_BINARY),
                media_type: 'image/*',
            ),
        ]
    )]
    public function getIllustration(Request $request): Response
    {
        $illustration = (string) $request->getAttribute('illustration');
        $manager = new IllustrationManager();

        if (str_starts_with($illustration, IllustrationManager::CUSTOM_ILLUSTRATION_PREFIX)) {
            $file = $manager->getCustomIllustrationFile($manager->getCustomIconIdFromPrefixedString($illustration));
            $content = $file !== null && is_file($file) ? file_get_contents($file) : null;
            $mime = $content !== null ? mime_content_type($file) : '';
        } else {
            $content = $manager->getStandaloneIcon($illustration);
            $mime = 'image/svg+xml';
        }

        if ($content === null) {
            return self::getNotFoundErrorResponse();
        }

        return new Response(200, [
            'Content-Type'  => $mime,
            'Cache-Control' => 'private, max-age=' . self::ILLUSTRATION_MAX_AGE,
        ], $content);
    }

    #[Route(path: '/Form/{id}/Session', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[RouteVersion(introduced: '2.4')]
    #[Doc\Route(
        description: 'Get a single use code that opens the page of a form inside a third-party application, if the current user can answer it',
        parameters: [
            new Doc\Parameter(
                name: 'id',
                schema: new Doc\Schema(Doc\Schema::TYPE_INTEGER),
                location: Doc\Parameter::LOCATION_PATH,
            ),
        ],
        responses: [
            new Doc\Response(schema: new Doc\SchemaReference('HelpdeskFormSession')),
        ]
    )]
    public function openFormSession(Request $request): Response
    {
        $form = Form::getById((int) $request->getAttribute('id'));
        if (!$form instanceof Form) {
            return self::getNotFoundErrorResponse();
        }

        $client = Router::getInstance()->getCurrentClient();
        $session_info = Session::getCurrentSessionInfo();

        // The code opens a web session: API clients must not get a central one.
        if (
            !isset($client['token_id'])
            || !$this->isRequestedContextActive($request)
            || Session::getCurrentInterface() !== 'helpdesk'
            || $session_info === null
            || !$form->isAccessibleFromEntities($session_info->getActiveEntitiesIds())
            || !FormAccessControlManager::getInstance()->canAnswerForm(
                $form,
                new FormAccessParameters(session_info: $session_info)
            )
        ) {
            return self::getAccessDeniedErrorResponse();
        }

        return new JSONResponse([
            'path'       => '/Form/ApiSession',
            'header'     => ApiFormSession::CODE_HEADER,
            'code'       => ApiFormSession::createCode($form, $client['client_id'], $client['token_id']),
            'expires_in' => ApiFormSession::CODE_LIFETIME,
        ]);
    }

    /**
     * The router silently keeps the default profile and entity when the requested ones are refused.
     */
    private function isRequestedContextActive(Request $request): bool
    {
        $profile = $request->getHeaderLine('GLPI-Profile');
        $entity = $request->getHeaderLine('GLPI-Entity');

        return ($profile === '' || $profile === (string) $_SESSION['glpiactiveprofile']['id'])
            && ($entity === '' || $entity === (string) Session::getActiveEntity());
    }

    /** @return array<string, mixed> */
    private function formatCatalogItem(ServiceCatalogItemInterface $item): array
    {
        $type = match (true) {
            $item instanceof Form => self::TYPE_FORM,
            $item instanceof Category => self::TYPE_CATEGORY,
            default => self::TYPE_OTHER,
        };

        return [
            'id'          => $item instanceof Form || $item instanceof Category ? $item->getID() : null,
            'type'        => $type,
            'form_id'     => $item instanceof Form ? $item->getID() : null,
            'category_id' => $item instanceof Category ? $item->getID() : null,
        ] + $this->describe(
            $item->getServiceCatalogItemTitle(),
            $item->getServiceCatalogItemDescription(),
            $item->getServiceCatalogItemIllustration()
        );
    }

    /** @return array{title: string, description: string, icon_url: string} */
    private function describe(string $title, string $description, string $illustration): array
    {
        return [
            'title'       => $title,
            'description' => trim(RichText::getTextFromHtml($description, keep_presentation: false)),
            'icon_url'    => self::getAPIPathForRouteFunction(self::class, 'getIllustration', [
                'illustration' => $illustration ?: IllustrationManager::DEFAULT_ILLUSTRATION,
            ]),
        ];
    }
}
