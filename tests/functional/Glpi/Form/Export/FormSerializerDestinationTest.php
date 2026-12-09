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

use CommonITILObject_CommonITILObject;
use Glpi\DBAL\JsonFieldInterface;
use Glpi\Form\Destination\CommonITILField\AssigneeField;
use Glpi\Form\Destination\CommonITILField\AssigneeFieldConfig;
use Glpi\Form\Destination\CommonITILField\AssociatedItemsField;
use Glpi\Form\Destination\CommonITILField\AssociatedItemsFieldConfig;
use Glpi\Form\Destination\CommonITILField\AssociatedItemsFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ContentField;
use Glpi\Form\Destination\CommonITILField\EntityField;
use Glpi\Form\Destination\CommonITILField\EntityFieldConfig;
use Glpi\Form\Destination\CommonITILField\EntityFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ImpactField;
use Glpi\Form\Destination\CommonITILField\ImpactFieldConfig;
use Glpi\Form\Destination\CommonITILField\ImpactFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ITILActorFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ITILCategoryField;
use Glpi\Form\Destination\CommonITILField\ITILCategoryFieldConfig;
use Glpi\Form\Destination\CommonITILField\ITILCategoryFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ITILFollowupField;
use Glpi\Form\Destination\CommonITILField\ITILFollowupFieldConfig;
use Glpi\Form\Destination\CommonITILField\ITILFollowupFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ITILTaskField;
use Glpi\Form\Destination\CommonITILField\ITILTaskFieldConfig;
use Glpi\Form\Destination\CommonITILField\ITILTaskFieldStrategy;
use Glpi\Form\Destination\CommonITILField\LinkedITILObjectsField;
use Glpi\Form\Destination\CommonITILField\LinkedITILObjectsFieldConfig;
use Glpi\Form\Destination\CommonITILField\LinkedITILObjectsFieldStrategy;
use Glpi\Form\Destination\CommonITILField\LinkedITILObjectsFieldStrategyConfig;
use Glpi\Form\Destination\CommonITILField\LocationField;
use Glpi\Form\Destination\CommonITILField\LocationFieldConfig;
use Glpi\Form\Destination\CommonITILField\LocationFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ObserverField;
use Glpi\Form\Destination\CommonITILField\ObserverFieldConfig;
use Glpi\Form\Destination\CommonITILField\OLATTOField;
use Glpi\Form\Destination\CommonITILField\OLATTOFieldConfig;
use Glpi\Form\Destination\CommonITILField\OLATTRField;
use Glpi\Form\Destination\CommonITILField\OLATTRFieldConfig;
use Glpi\Form\Destination\CommonITILField\RequesterField;
use Glpi\Form\Destination\CommonITILField\RequesterFieldConfig;
use Glpi\Form\Destination\CommonITILField\RequestSourceField;
use Glpi\Form\Destination\CommonITILField\RequestSourceFieldConfig;
use Glpi\Form\Destination\CommonITILField\RequestSourceFieldStrategy;
use Glpi\Form\Destination\CommonITILField\RequestTypeField;
use Glpi\Form\Destination\CommonITILField\RequestTypeFieldConfig;
use Glpi\Form\Destination\CommonITILField\RequestTypeFieldStrategy;
use Glpi\Form\Destination\CommonITILField\SimpleValueConfig;
use Glpi\Form\Destination\CommonITILField\SLATTOField;
use Glpi\Form\Destination\CommonITILField\SLATTOFieldConfig;
use Glpi\Form\Destination\CommonITILField\SLATTRFieldConfig;
use Glpi\Form\Destination\CommonITILField\SLMFieldStrategy;
use Glpi\Form\Destination\CommonITILField\TemplateField;
use Glpi\Form\Destination\CommonITILField\TemplateFieldConfig;
use Glpi\Form\Destination\CommonITILField\TemplateFieldStrategy;
use Glpi\Form\Destination\CommonITILField\TitleField;
use Glpi\Form\Destination\CommonITILField\UrgencyField;
use Glpi\Form\Destination\CommonITILField\UrgencyFieldConfig;
use Glpi\Form\Destination\CommonITILField\UrgencyFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ValidationField;
use Glpi\Form\Destination\CommonITILField\ValidationFieldConfig;
use Glpi\Form\Destination\CommonITILField\ValidationFieldStrategy;
use Glpi\Form\Destination\CommonITILField\ValidationFieldStrategyConfig;
use Glpi\Form\Destination\FormDestinationTicket;
use Glpi\Form\Export\Serializer\FormSerializer;
use Glpi\Form\Form;
use Glpi\Form\QuestionType\QuestionTypeActorsExtraDataConfig;
use Glpi\Form\QuestionType\QuestionTypeAssignee;
use Glpi\Form\QuestionType\QuestionTypeImpact;
use Glpi\Form\QuestionType\QuestionTypeItem;
use Glpi\Form\QuestionType\QuestionTypeItemDropdown;
use Glpi\Form\QuestionType\QuestionTypeItemDropdownExtraDataConfig;
use Glpi\Form\QuestionType\QuestionTypeItemExtraDataConfig;
use Glpi\Form\QuestionType\QuestionTypeObserver;
use Glpi\Form\QuestionType\QuestionTypeRequester;
use Glpi\Form\QuestionType\QuestionTypeRequestType;
use Glpi\Form\QuestionType\QuestionTypeUrgency;
use Glpi\Form\QuestionType\QuestionTypeUserDevice;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use SLM;
use Ticket;

use function PHPUnit\Framework\assertEquals;
use function Safe\json_decode;

final class FormSerializerDestinationTest extends DbTestCase
{
    use FormTesterTrait;

    private static FormSerializer $serializer;

    public static function setUpBeforeClass(): void
    {
        self::$serializer = new FormSerializer();
        parent::setUpBeforeClass();
    }

    public static function getFieldDestinationsWithSpecificValueProvider(): iterable
    {
        yield 'TitleField' => [
            'field_key' => TitleField::getKey(),
            'config'    => new SimpleValueConfig(value: 'My title'),
        ];

        yield 'ContentField' => [
            'field_key' => ContentField::getKey(),
            'config'    => new SimpleValueConfig(value: 'My content'),
        ];

        yield 'TemplateField' => [
            'field_key'        => TemplateField::getKey(),
            'config_fn'        => fn($created_items): TemplateFieldConfig => new TemplateFieldConfig(
                strategy: TemplateFieldStrategy::SPECIFIC_TEMPLATE,
                specific_template_id: $created_items[0]->getId()
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \TicketTemplate::class,
                    'input'    => [
                        'name'        => 'My ticket template',
                    ],
                ],
            ],
        ];

        yield 'ITILCategoryField' => [
            'field_key'        => ITILCategoryField::getKey(),
            'config_fn'        => fn($created_items): ITILCategoryFieldConfig => new ITILCategoryFieldConfig(
                strategy: ITILCategoryFieldStrategy::SPECIFIC_VALUE,
                specific_itilcategory_id: $created_items[0]->getId()
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \ITILCategory::class,
                    'input'    => [
                        'name'        => 'My ITIL category',
                    ],
                ],
            ],
        ];

        yield 'EntityField' => [
            'field_key'        => EntityField::getKey(),
            'config_fn'        => fn($created_items): EntityFieldConfig => new EntityFieldConfig(
                strategy: EntityFieldStrategy::SPECIFIC_VALUE,
                specific_entity_id: $created_items[0]->getId()
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \Entity::class,
                    'input'    => [
                        'name' => 'My entity',
                    ],
                ],
            ],
        ];

        yield 'LocationField' => [
            'field_key'        => LocationField::getKey(),
            'config_fn'        => fn($created_items): LocationFieldConfig => new LocationFieldConfig(
                strategy: LocationFieldStrategy::SPECIFIC_VALUE,
                specific_location_id: $created_items[0]->getId()
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \Location::class,
                    'input'    => [
                        'name' => 'My location',
                    ],
                ],
            ],
        ];

        yield 'AssociatedItemsField' => [
            'field_key'        => AssociatedItemsField::getKey(),
            'config_fn'        => fn($created_items): AssociatedItemsFieldConfig => new AssociatedItemsFieldConfig(
                strategies: [AssociatedItemsFieldStrategy::SPECIFIC_VALUES],
                specific_associated_items: [
                    \Computer::class => [$created_items[0]->getId()],
                    \Monitor::class  => [$created_items[1]->getId()],
                ]
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \Computer::class,
                    'input'    => [
                        'name' => 'My computer',
                    ],
                ],
                [
                    'itemtype' => \Monitor::class,
                    'input'    => [
                        'name' => 'My monitor',
                    ],
                ],
            ],
            'keys_to_ignore' => [],
        ];

        yield 'ITILFollowupField' => [
            'field_key'        => ITILFollowupField::getKey(),
            'config_fn'        => fn($created_items): ITILFollowupFieldConfig => new ITILFollowupFieldConfig(
                strategy: ITILFollowupFieldStrategy::SPECIFIC_VALUES,
                specific_itilfollowuptemplates_ids: [$created_items[0]->getId()]
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \ITILFollowupTemplate::class,
                    'input'    => [
                        'name' => 'My ITIL followup template',
                    ],
                ],
            ],
        ];

        yield 'ITILFollowupField with specific content' => [
            'field_key' => ITILFollowupField::getKey(),
            'config'    => new ITILFollowupFieldConfig(
                strategy: ITILFollowupFieldStrategy::SPECIFIC_CONTENT,
                specific_content: '<p>ENTREE VALIDEE</p>',
            ),
            // Empty templates list is not stored
            'keys_to_ignore' => [ITILFollowupFieldConfig::ITILFOLLOWUPTEMPLATE_IDS],
        ];

        yield 'RequestSourceField' => [
            'field_key'        => RequestSourceField::getKey(),
            'config_fn'        => fn($created_items): RequestSourceFieldConfig => new RequestSourceFieldConfig(
                strategy: RequestSourceFieldStrategy::SPECIFIC_VALUE,
                specific_request_source: $created_items[0]->getId()
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \RequestType::class,
                    'input'    => [
                        'name' => 'My request source',
                    ],
                ],
            ],
        ];

        yield 'ValidationField' => [
            'field_key'        => ValidationField::getKey(),
            'config_fn'        => fn($created_items): ValidationFieldConfig => new ValidationFieldConfig([
                new ValidationFieldStrategyConfig(
                    strategy: ValidationFieldStrategy::SPECIFIC_ACTORS,
                    specific_actors: [
                        \User::class => [$created_items[0]->getId()],
                        \Group::class => [$created_items[1]->getId()],
                    ]
                ),
            ]),
            'items_to_create'  => [
                [
                    'itemtype' => \User::class,
                    'input'    => [
                        'name' => 'My user',
                    ],
                ],
                [
                    'itemtype' => \Group::class,
                    'input'    => [
                        'name' => 'My group',
                    ],
                ],
            ],
            'check_fn' => function ($imported_destinations, $created_items): void {
                assertEquals(
                    (new ValidationFieldConfig([
                        new ValidationFieldStrategyConfig(
                            strategy: ValidationFieldStrategy::SPECIFIC_ACTORS,
                            specific_actors: [
                                \User::class => [$created_items[0]->getId()],
                                \Group::class => [$created_items[1]->getId()],
                            ]
                        ),
                    ]))->jsonSerialize(),
                    end($imported_destinations)->getConfig()[ValidationField::getKey()]
                );
            },
        ];

        yield 'ValidationField with specific validation templates' => [
            'field_key'        => ValidationField::getKey(),
            'config_fn'        => fn($created_items): ValidationFieldConfig => new ValidationFieldConfig([
                new ValidationFieldStrategyConfig(
                    strategy: ValidationFieldStrategy::SPECIFIC_VALUES,
                    specific_validationtemplate_ids: [$created_items[0]->getId()],
                    specific_validation_step_id: $created_items[1]->getId()
                ),
            ]),
            'items_to_create'  => [
                [
                    'itemtype' => \ITILValidationTemplate::class,
                    'input'    => [
                        'name' => 'My validation template',
                    ],
                ],
                [
                    'itemtype' => \ValidationStep::class,
                    'input'    => [
                        'name'                                => 'My validation step',
                        'minimal_required_validation_percent' => 100,
                    ],
                ],
            ],
        ];

        yield 'ValidationField without validation step' => [
            'field_key'        => ValidationField::getKey(),
            'config_fn'        => fn($created_items): ValidationFieldConfig => new ValidationFieldConfig([
                new ValidationFieldStrategyConfig(
                    strategy: ValidationFieldStrategy::SPECIFIC_VALUES,
                    specific_validationtemplate_ids: [$created_items[0]->getId()],
                    specific_validation_step_id: 0
                ),
            ]),
            'items_to_create'  => [
                [
                    'itemtype' => \ITILValidationTemplate::class,
                    'input'    => [
                        'name' => 'My validation template',
                    ],
                ],
            ],
        ];

        yield 'ITILTaskField' => [
            'field_key' => ITILTaskField::getKey(),
            'config_fn' => fn($created_items): ITILTaskFieldConfig => new ITILTaskFieldConfig(
                strategy: ITILTaskFieldStrategy::SPECIFIC_VALUES,
                specific_itiltasktemplates_ids: [$created_items[0]->getId()]
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \TaskTemplate::class,
                    'input'    => [
                        'name' => 'My ITIL task',
                    ],
                ],
            ],
        ];

        yield 'RequesterField' => [
            'field_key' => RequesterField::getKey(),
            'config_fn' => fn($created_items): RequesterFieldConfig => new RequesterFieldConfig(
                strategies: [ITILActorFieldStrategy::SPECIFIC_VALUES],
                specific_itilactors_ids: [
                    getForeignKeyFieldForItemType(\User::class) . '-' . $created_items[0]->getId(),
                    getForeignKeyFieldForItemType(\Group::class) . '-' . $created_items[1]->getId(),
                    getForeignKeyFieldForItemType(\Supplier::class) . '-' . $created_items[2]->getId(),
                ]
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \User::class,
                    'input'    => [
                        'name' => 'My user',
                    ],
                ],
                [
                    'itemtype' => \Group::class,
                    'input'    => [
                        'name' => 'My group',
                    ],
                ],
                [
                    'itemtype' => \Supplier::class,
                    'input'    => [
                        'name' => 'My supplier',
                    ],
                ],
            ],
            'check_fn' => function ($imported_destinations, $created_items): void {
                assertEquals(
                    (new RequesterFieldConfig(
                        strategies: [ITILActorFieldStrategy::SPECIFIC_VALUES],
                        specific_itilactors_ids: [
                            \User::class => [$created_items[0]->getId()],
                            \Group::class => [$created_items[1]->getId()],
                            \Supplier::class => [$created_items[2]->getId()],
                        ]
                    ))->jsonSerialize(),
                    end($imported_destinations)->getConfig()[RequesterField::getKey()]
                );
            },
        ];

        yield 'ObserverField' => [
            'field_key' => ObserverField::getKey(),
            'config_fn' => fn($created_items): ObserverFieldConfig => new ObserverFieldConfig(
                strategies: [ITILActorFieldStrategy::SPECIFIC_VALUES],
                specific_itilactors_ids: [
                    getForeignKeyFieldForItemType(\User::class) . '-' . $created_items[0]->getId(),
                    getForeignKeyFieldForItemType(\Group::class) . '-' . $created_items[1]->getId(),
                ]
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \User::class,
                    'input'    => [
                        'name' => 'My user',
                    ],
                ],
                [
                    'itemtype' => \Group::class,
                    'input'    => [
                        'name' => 'My group',
                    ],
                ],
            ],
            'check_fn' => function ($imported_destinations, $created_items): void {
                assertEquals(
                    (new ObserverFieldConfig(
                        strategies: [ITILActorFieldStrategy::SPECIFIC_VALUES],
                        specific_itilactors_ids: [
                            \User::class => [$created_items[0]->getId()],
                            \Group::class => [$created_items[1]->getId()],
                        ]
                    ))->jsonSerialize(),
                    end($imported_destinations)->getConfig()[ObserverField::getKey()]
                );
            },
        ];

        yield 'AssigneeField' => [
            'field_key' => AssigneeField::getKey(),
            'config_fn' => fn($created_items): AssigneeFieldConfig => new AssigneeFieldConfig(
                strategies: [ITILActorFieldStrategy::SPECIFIC_VALUES],
                specific_itilactors_ids: [
                    getForeignKeyFieldForItemType(\User::class) . '-' . $created_items[0]->getId(),
                    getForeignKeyFieldForItemType(\Group::class) . '-' . $created_items[1]->getId(),
                ]
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \User::class,
                    'input'    => [
                        'name' => 'My user',
                    ],
                ],
                [
                    'itemtype' => \Group::class,
                    'input'    => [
                        'name' => 'My group',
                    ],
                ],
            ],
            'check_fn' => function ($imported_destinations, $created_items): void {
                assertEquals(
                    (new AssigneeFieldConfig(
                        strategies: [ITILActorFieldStrategy::SPECIFIC_VALUES],
                        specific_itilactors_ids: [
                            \User::class => [$created_items[0]->getId()],
                            \Group::class => [$created_items[1]->getId()],
                        ]
                    ))->jsonSerialize(),
                    end($imported_destinations)->getConfig()[AssigneeField::getKey()]
                );
            },
        ];

        yield 'SLATTOField' => [
            'field_key' => SLATTOField::getKey(),
            'config_fn' => fn($created_items): SLATTOFieldConfig => new SLATTOFieldConfig(
                strategy: SLMFieldStrategy::SPECIFIC_VALUE,
                specific_slm_id: $created_items[0]->getId()
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \SLA::class,
                    'input'    => [
                        'name'            => 'My SLA',
                        'type'            => SLM::TTO,
                        'number_time'     => 4,
                        'definition_time' => 'hour',
                    ],
                ],
            ],
        ];

        yield 'SLATTRField' => [
            'field_key' => SLATTOField::getKey(),
            'config_fn' => fn($created_items): SLATTRFieldConfig => new SLATTRFieldConfig(
                strategy: SLMFieldStrategy::SPECIFIC_VALUE,
                specific_slm_id: $created_items[0]->getId()
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \SLA::class,
                    'input'    => [
                        'name'            => 'My SLA',
                        'type'            => SLM::TTR,
                        'number_time'     => 4,
                        'definition_time' => 'hour',
                    ],
                ],
            ],
        ];

        yield 'OLATTRField' => [
            'field_key' => OLATTRField::getKey(),
            'config_fn' => fn($created_items): OLATTRFieldConfig => new OLATTRFieldConfig(
                strategy: SLMFieldStrategy::SPECIFIC_VALUE,
                specific_slm_id: $created_items[0]->getId()
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \OLA::class,
                    'input'    => [
                        'name'            => 'My OLA',
                        'type'            => SLM::TTR,
                        'number_time'     => 4,
                        'definition_time' => 'hour',
                        'groups_id'      => getItemByTypeName(\Group::class, '_test_group_1', true),
                    ],
                ],
            ],
        ];

        yield 'OLATTOField' => [
            'field_key' => OLATTOField::getKey(),
            'config_fn' => fn($created_items): OLATTOFieldConfig => new OLATTOFieldConfig(
                strategy: SLMFieldStrategy::SPECIFIC_VALUE,
                specific_slm_id: $created_items[0]->getId()
            ),
            'items_to_create'  => [
                [
                    'itemtype' => \OLA::class,
                    'input'    => [
                        'name'            => 'My OLA',
                        'type'            => SLM::TTO,
                        'number_time'     => 4,
                        'definition_time' => 'hour',
                        'groups_id'      => getItemByTypeName(\Group::class, '_test_group_1', true),
                    ],
                ],
            ],
        ];

        yield 'UrgencyField' => [
            'field_key' => UrgencyField::getKey(),
            'config' => new UrgencyFieldConfig(
                strategy: UrgencyFieldStrategy::SPECIFIC_VALUE,
                specific_urgency_value: 5
            ),
        ];

        yield 'ImpactField' => [
            'field_key' => ImpactField::getKey(),
            'config' => new ImpactFieldConfig(
                strategy: ImpactFieldStrategy::SPECIFIC_VALUE,
                specific_impact_value: 4
            ),
        ];

        yield 'RequestTypeField' => [
            'field_key' => RequestTypeField::getKey(),
            'config' => new RequestTypeFieldConfig(
                strategy: RequestTypeFieldStrategy::SPECIFIC_VALUE,
                specific_request_type: Ticket::DEMAND_TYPE
            ),
        ];

        yield 'LinkedITILObjectsField' => [
            'field_key' => LinkedITILObjectsField::getKey(),
            'config_fn' => fn($created_items): LinkedITILObjectsFieldConfig => new LinkedITILObjectsFieldConfig(
                strategy_configs: [
                    new LinkedITILObjectsFieldStrategyConfig(
                        strategy: LinkedITILObjectsFieldStrategy::SPECIFIC_VALUES,
                        specific_itilobject: [
                            [
                                'itemtype' => Ticket::class,
                                'id'      => $created_items[0]->getId(),
                            ],
                        ]
                    ),
                ]
            ),
            'items_to_create'  => [
                [
                    'itemtype' => Ticket::class,
                    'input'    => [
                        'name'    => 'My ticket',
                        'content' => 'My ticket content',
                    ],
                ],
            ],
        ];
    }

    #[DataProvider('getFieldDestinationsWithSpecificValueProvider')]
    public function testImportAndExportForDestinationFieldWithSpecificValueStrategy(
        string $field_key,
        ?JsonFieldInterface $config = null,
        ?callable $config_fn = null,
        array $items_to_create = [],
        ?callable $check_fn = null,
        array $keys_to_ignore = []
    ) {
        $this->login();

        $created_items = [];
        foreach ($items_to_create as $item) {
            if ((new $item['itemtype']())->isEntityAssign()) {
                $item['input']['entities_id'] = $this->getTestRootEntity(only_id: true);
            }

            $created_items[] = $this->createItem(
                $item['itemtype'],
                $item['input']
            );
        }

        if ($config === null) {
            $config = $config_fn($created_items);
        }

        $imported_form = $this->checkImportAndExport(
            $field_key,
            $config
        );
        $imported_destinations = $imported_form->getDestinations();

        if ($check_fn === null) {
            $this->assertEquals(
                array_diff_key(
                    $config->jsonSerialize(),
                    array_flip($keys_to_ignore)
                ),
                end($imported_destinations)->getConfig()[$field_key]
            );
        } else {
            $check_fn($imported_destinations, $created_items);
        }
    }

    public function testExportValidationFieldWithSpecificValidationTemplates(): void
    {
        // Arrange: create a form whose destination uses a specific validation template and step
        $this->login();
        $template = $this->createItem(\ITILValidationTemplate::class, [
            'name'        => 'My validation template',
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $step = $this->createItem(\ValidationStep::class, [
            'name'                                => 'My validation step',
            'minimal_required_validation_percent' => 100,
        ]);
        $form = $this->createForm($this->getFormBuilderWithTicketDestination());
        $destinations = $form->getDestinations();
        $destination = end($destinations);
        $config = new ValidationFieldConfig([
            new ValidationFieldStrategyConfig(
                strategy: ValidationFieldStrategy::SPECIFIC_VALUES,
                specific_validationtemplate_ids: [$template->getId()],
                specific_validation_step_id: $step->getId()
            ),
        ]);
        $this->updateItem(
            $destination::getType(),
            $destination->getId(),
            ['config' => [ValidationField::getKey() => $config->jsonSerialize()]],
            ["config"],
        );

        // Act: export to JSON
        $data = json_decode($this->exportForm($form), true);

        // Assert: the template and step are exported by name and declared as requirements
        $exported_config = $data['forms'][0]['destinations'][0]['config'][ValidationField::getKey()];
        $exported_strategy_config = $exported_config[ValidationFieldConfig::STRATEGY_CONFIGS][0];
        $this->assertEquals(
            ['My validation template'],
            $exported_strategy_config[ValidationFieldStrategyConfig::SPECIFIC_VALIDATION_TEMPLATE_IDS]
        );
        $this->assertEquals(
            'My validation step',
            $exported_strategy_config[ValidationFieldStrategyConfig::SPECIFIC_VALIDATION_STEP_ID]
        );
        $this->assertContains(
            ['itemtype' => \ITILValidationTemplate::class, 'name' => 'My validation template'],
            $data['forms'][0]['data_requirements']
        );
        $this->assertContains(
            ['itemtype' => \ValidationStep::class, 'name' => 'My validation step'],
            $data['forms'][0]['data_requirements']
        );
    }

    public static function getFieldDestinationsWithSpecificQuestionProvider(): iterable
    {
        yield 'ITILCategoryField' => [
            'field_key' => ITILCategoryField::getKey(),
            'config_fn'    => fn($questions): ITILCategoryFieldConfig => new ITILCategoryFieldConfig(
                strategy: ITILCategoryFieldStrategy::SPECIFIC_ANSWER,
                specific_question_id: current($questions)->getId(),
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeItemDropdown::class,
                    'extra_data' => json_encode((new QuestionTypeItemDropdownExtraDataConfig(
                        itemtype: \ITILCategory::class
                    ))),
                ],
            ],
        ];

        yield 'EntityField' => [
            'field_key' => EntityField::getKey(),
            'config_fn'    => fn($questions): EntityFieldConfig => new EntityFieldConfig(
                strategy: EntityFieldStrategy::SPECIFIC_ANSWER,
                specific_question_id: current($questions)->getId(),
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeItem::class,
                    'extra_data' => json_encode((new QuestionTypeItemExtraDataConfig(
                        itemtype: \Entity::class
                    ))->jsonSerialize()),
                ],
            ],
        ];

        yield 'LocationField' => [
            'field_key' => LocationField::getKey(),
            'config_fn'    => fn($questions): LocationFieldConfig => new LocationFieldConfig(
                strategy: LocationFieldStrategy::SPECIFIC_ANSWER,
                specific_question_id: current($questions)->getId(),
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeItemDropdown::class,
                    'extra_data' => json_encode((new QuestionTypeItemDropdownExtraDataConfig(
                        itemtype: \Location::class
                    ))->jsonSerialize()),
                ],
            ],
        ];

        yield 'AssociatedItemsField' => [
            'field_key' => AssociatedItemsField::getKey(),
            'config_fn'    => fn($questions): AssociatedItemsFieldConfig => new AssociatedItemsFieldConfig(
                strategies: [AssociatedItemsFieldStrategy::SPECIFIC_ANSWERS],
                specific_question_ids: [
                    current($questions)->getId(),
                    next($questions)->getId(),
                ],
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeItem::class,
                    'extra_data' => json_encode((new QuestionTypeItemExtraDataConfig(
                        itemtype: \Computer::class
                    ))->jsonSerialize()),
                ],
                [
                    'type' => QuestionTypeUserDevice::class,
                ],
            ],
            'question_id_key' => 'specific_question_ids',
        ];

        yield 'ValidationField' => [
            'field_key' => ValidationField::getKey(),
            'config_fn'    => fn($questions): ValidationFieldConfig => new ValidationFieldConfig([
                new ValidationFieldStrategyConfig(
                    strategy: ValidationFieldStrategy::SPECIFIC_ANSWERS,
                    specific_question_ids: [
                        current($questions)->getId(),
                        next($questions)->getId(),
                        next($questions)->getId(),
                        next($questions)->getId(),
                    ],
                ),
            ]),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeItem::class,
                    'extra_data' => json_encode((new QuestionTypeItemExtraDataConfig(
                        itemtype: \User::class
                    ))->jsonSerialize()),
                ],
                [
                    'type' => QuestionTypeItem::class,
                    'extra_data' => json_encode((new QuestionTypeItemExtraDataConfig(
                        itemtype: \Group::class
                    ))->jsonSerialize()),
                ],
                [
                    'type' => QuestionTypeObserver::class,
                ],
                [
                    'type' => QuestionTypeAssignee::class,
                ],
            ],
            'question_id_key' => 'specific_question_ids',
            'question_id_extractor' => function (array $config) {
                // Extract question IDs from the first strategy config that has them
                foreach ($config['strategy_configs'] as $strategy_config) {
                    if (isset($strategy_config['specific_question_ids'])) {
                        return $strategy_config['specific_question_ids'];
                    }
                }
                return [];
            },
        ];

        yield 'RequesterField' => [
            'field_key' => RequesterField::getKey(),
            'config_fn' => fn($questions): RequesterFieldConfig => new RequesterFieldConfig(
                strategies: [ITILActorFieldStrategy::SPECIFIC_ANSWERS],
                specific_question_ids: [
                    current($questions)->getId(),
                    next($questions)->getId(),
                ],
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeRequester::class,
                ],
                [
                    'type' => QuestionTypeRequester::class,
                    'extra_data' => json_encode((new QuestionTypeActorsExtraDataConfig(
                        is_multiple_actors: true
                    ))->jsonSerialize()),
                ],
            ],
            'question_id_key' => 'specific_question_ids',
        ];

        yield 'ObserverField' => [
            'field_key' => ObserverField::getKey(),
            'config_fn' => fn($questions): ObserverFieldConfig => new ObserverFieldConfig(
                strategies: [ITILActorFieldStrategy::SPECIFIC_ANSWERS],
                specific_question_ids: [
                    current($questions)->getId(),
                    next($questions)->getId(),
                ],
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeObserver::class,
                ],
                [
                    'type' => QuestionTypeObserver::class,
                    'extra_data' => json_encode((new QuestionTypeActorsExtraDataConfig(
                        is_multiple_actors: true
                    ))->jsonSerialize()),
                ],
            ],
            'question_id_key' => 'specific_question_ids',
        ];

        yield 'AssigneeField' => [
            'field_key' => AssigneeField::getKey(),
            'config_fn' => fn($questions): AssigneeFieldConfig => new AssigneeFieldConfig(
                strategies: [ITILActorFieldStrategy::SPECIFIC_ANSWERS],
                specific_question_ids: [
                    current($questions)->getId(),
                    next($questions)->getId(),
                ],
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeAssignee::class,
                ],
                [
                    'type' => QuestionTypeAssignee::class,
                    'extra_data' => json_encode((new QuestionTypeActorsExtraDataConfig(
                        is_multiple_actors: true
                    ))->jsonSerialize()),
                ],
            ],
            'question_id_key' => 'specific_question_ids',
        ];

        yield 'UrgencyField' => [
            'field_key' => UrgencyField::getKey(),
            'config_fn'    => fn($questions): UrgencyFieldConfig => new UrgencyFieldConfig(
                strategy: UrgencyFieldStrategy::SPECIFIC_ANSWER,
                specific_question_id: current($questions)->getId(),
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeUrgency::class,
                ],
            ],
        ];

        yield 'ImpactField' => [
            'field_key' => ImpactField::getKey(),
            'config_fn'    => fn($questions): ImpactFieldConfig => new ImpactFieldConfig(
                strategy: ImpactFieldStrategy::SPECIFIC_ANSWER,
                specific_question_id: current($questions)->getId(),
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeImpact::class,
                ],
            ],
        ];

        yield 'RequestTypeField' => [
            'field_key' => RequestTypeField::getKey(),
            'config_fn'    => fn($questions): RequestTypeFieldConfig => new RequestTypeFieldConfig(
                strategy: RequestTypeFieldStrategy::SPECIFIC_ANSWER,
                specific_question_id: current($questions)->getId(),
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeRequestType::class,
                ],
            ],
        ];

        yield 'LinkedITILObjectsField' => [
            'field_key' => LinkedITILObjectsField::getKey(),
            'config_fn'    => fn($questions): LinkedITILObjectsFieldConfig => new LinkedITILObjectsFieldConfig(
                strategy_configs: [
                    new LinkedITILObjectsFieldStrategyConfig(
                        strategy: LinkedITILObjectsFieldStrategy::SPECIFIC_ANSWERS,
                        linktype: CommonITILObject_CommonITILObject::LINK_TO,
                        specific_question_ids: [current($questions)->getId()],
                    ),
                ]
            ),
            'questions_to_create' => [
                [
                    'type' => QuestionTypeItem::class,
                    'extra_data' => json_encode((new QuestionTypeItemExtraDataConfig(
                        itemtype: Ticket::class
                    ))->jsonSerialize()),
                ],
            ],
            'question_id_key' => 'specific_question_ids',
            'question_id_extractor' => function (array $config) {
                // Extract question IDs from the first strategy config that has them
                foreach ($config['strategy_configs'] as $strategy_config) {
                    if (isset($strategy_config['specific_question_ids'])) {
                        return $strategy_config['specific_question_ids'];
                    }
                }
                return [];
            },
        ];
    }

    #[DataProvider('getFieldDestinationsWithSpecificQuestionProvider')]
    public function testImportAndExportForDestinationFieldWithSpecificQuestionStrategy(
        string $field_key,
        ?JsonFieldInterface $config = null,
        ?callable $config_fn = null,
        array $questions_to_create = [],
        string $question_id_key = 'specific_question_id',
        ?callable $question_id_extractor = null
    ) {
        $this->login();

        $question_names = [];
        $form_builder = $this->getFormBuilderWithTicketDestination();
        foreach ($questions_to_create as $question_data) {
            $question_names[] = sprintf('%s - %s', $question_data['type'], count($question_names));
            $form_builder->addQuestion(
                $question_names[count($question_names) - 1],
                $question_data['type'],
                $question_data['default_value'] ?? '',
                $question_data['extra_data'] ?? ''
            );
        }
        $form = $this->createForm($form_builder);

        if ($config === null) {
            $config = $config_fn($form->getQuestions());
        }

        $imported_form = $this->checkImportAndExport(
            $field_key,
            $config,
            $form
        );
        $imported_destinations = $imported_form->getDestinations();

        // Extract question IDs from original and imported configs using the appropriate strategy
        if ($question_id_extractor !== null) {
            $original_question_ids = $question_id_extractor($config->jsonSerialize());
            $imported_question_ids = $question_id_extractor(end($imported_destinations)->getConfig()[$field_key]);
        } else {
            $original_question_ids = $config->jsonSerialize()[$question_id_key];
            $imported_question_ids = end($imported_destinations)->getConfig()[$field_key][$question_id_key];
        }

        $this->assertNotEquals($original_question_ids, $imported_question_ids);

        if (is_array($original_question_ids)) {
            foreach ($original_question_ids as $key => $question_id) {
                // Retrieve the question id from the imported form
                $this->assertEquals(
                    $form->getQuestions()[$question_id]->getName(),
                    $imported_form->getQuestions()[$imported_question_ids[$key]]->getName()
                );
            }
        } else {
            $this->assertEquals(
                $form->getQuestions()[$original_question_ids]->getName(),
                $imported_form->getQuestions()[$imported_question_ids]->getName()
            );
        }
    }

    public static function getFieldDestinationsWithSpecificDestinationProvider(): iterable
    {
        yield 'LinkedITILObjectsField' => [
            'field_key' => LinkedITILObjectsField::getKey(),
            'config_fn'    => fn($destinations): LinkedITILObjectsFieldConfig => new LinkedITILObjectsFieldConfig(
                strategy_configs: [
                    new LinkedITILObjectsFieldStrategyConfig(
                        strategy: LinkedITILObjectsFieldStrategy::SPECIFIC_DESTINATIONS,
                        linktype: CommonITILObject_CommonITILObject::LINK_TO,
                        specific_destination_ids: [current($destinations)->getId()],
                    ),
                ]
            ),
            'destination_to_create' => [
                [
                    'type' => FormDestinationTicket::class,
                    'name' => 'My ticket destination',
                ],
            ],
            'destination_id_key' => 'specific_question_ids',
            'destination_id_extractor' => function (array $config) {
                // Extract question IDs from the first strategy config that has them
                foreach ($config['strategy_configs'] as $strategy_config) {
                    if (isset($strategy_config['specific_destination_ids'])) {
                        return $strategy_config['specific_destination_ids'];
                    }
                }
                return [];
            },
        ];
    }

    #[DataProvider('getFieldDestinationsWithSpecificDestinationProvider')]
    public function testImportAndExportForDestinationFieldWithSpecificDestinationStrategy(
        string $field_key,
        ?JsonFieldInterface $config                = null,
        ?callable           $config_fn             = null,
        array               $destination_to_create = [],
        string              $destination_id_key    = 'specific_destination_id',
        ?callable           $destination_id_extractor = null
    ) {
        $this->login();

        $form_builder = $this->getFormBuilderWithTicketDestination();
        foreach ($destination_to_create as $destination_data) {
            $form_builder->addDestination(
                $destination_data['type'],
                $destination_data['name']
            );
        }
        $form = $this->createForm($form_builder);

        if ($config === null) {
            $config = $config_fn($form->getDestinations());
        }

        $imported_form = $this->checkImportAndExport(
            $field_key,
            $config,
            $form,
            2 // We expect 2 destinations after import (the original one + the one created for the test
        );
        $imported_destinations = $imported_form->getDestinations();

        // Extract question IDs from original and imported configs using the appropriate strategy
        if ($destination_id_extractor !== null) {
            $original_destination_ids = $destination_id_extractor($config->jsonSerialize());
            $imported_destination_ids = $destination_id_extractor(end($imported_destinations)->getConfig()[$field_key]);
        } else {
            $original_destination_ids = $config->jsonSerialize()[$destination_id_key];
            $imported_destination_ids = end($imported_destinations)->getConfig()[$field_key][$destination_id_key];
        }

        $this->assertNotEquals($original_destination_ids, $imported_destination_ids);

        if (is_array($original_destination_ids)) {
            foreach ($original_destination_ids as $key => $destination_id) {
                // Retrieve the destination id from the imported form
                $this->assertEquals(
                    $form->getDestinations()[$destination_id]->getName(),
                    $imported_form->getDestinations()[$imported_destination_ids[$key]]->getName()
                );
            }
        } else {
            $this->assertEquals(
                $form->getDestinations()[$original_destination_ids]->getName(),
                $imported_form->getDestinations()[$imported_destination_ids]->getName()
            );
        }
    }

    /**
     * Check the import and export process for a given key
     *
     * @param string $key
     * @param JsonFieldInterface $config
     * @param string[] $keys_to_skip
     * @param Form|null $form
     * @return Form The imported form
     */
    private function checkImportAndExport(
        string $key,
        JsonFieldInterface $config,
        ?Form $form = null,
        int $destinations_count = 1
    ): Form {
        if ($form === null) {
            $form = $this->createForm($this->getFormBuilderWithTicketDestination());
        }

        // Insert config into the second destination
        $destinations = $form->getDestinations();
        $destination = end($destinations);
        $this->updateItem(
            $destination::getType(),
            $destination->getId(),
            ['config' => [$key => $config->jsonSerialize()]],
            ["config"],
        );

        // Export and import process
        $imported_form = $this->exportAndImportForm($form);
        $imported_destinations = $imported_form->getDestinations();

        $this->assertCount($destinations_count, $imported_destinations);

        return $imported_form;
    }

    private function getFormBuilderWithTicketDestination(): FormBuilder
    {
        $builder = new FormBuilder();
        return $builder;
    }
}
