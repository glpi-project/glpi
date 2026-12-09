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

namespace tests\units\Glpi\Form\Destination\CommonITILField;

use CommonITILObject;
use Glpi\Form\AnswersHandler\AnswersHandler;
use Glpi\Form\Destination\CommonITILField\SLATTRField;
use Glpi\Form\Destination\CommonITILField\SLATTRFieldConfig;
use Glpi\Form\Destination\CommonITILField\SLMFieldStrategy;
use Glpi\Form\Destination\FormDestinationChange;
use Glpi\Form\Form;
use Glpi\Form\QuestionType\QuestionTypeDateTime;
use Glpi\Form\QuestionType\QuestionTypeDateTimeExtraDataConfig;
use Glpi\Tests\AbstractDestinationFieldTest;
use Glpi\Tests\FormBuilder;
use Glpi\Tests\FormTesterTrait;
use Override;
use SLA;
use SLM;
use Ticket;
use TicketTemplatePredefinedField;

final class SLATTRFieldTest extends AbstractDestinationFieldTest
{
    use FormTesterTrait;

    public function testDefaultTemplateWithPredefinedField(): void
    {
        $this->login();
        $default_template = (new Ticket())->getITILTemplateToUse(
            entities_id: $_SESSION["glpiactive_entity"]
        );

        $created_sla_ttr = $this->createItem(
            SLA::class,
            [
                'name'            => 'SLATTR',
                'type'            => SLM::TTR,
                'number_time'     => 1,
                'definition_time' => 'hour',
            ]
        );
        $this->createItem(
            TicketTemplatePredefinedField::class,
            [
                'tickettemplates_id' => $default_template->getID(),
                'num'                => 30,
                'value'              => $created_sla_ttr->getID(),
            ]
        );

        $this->checkSLATTRFieldConfiguration(
            form: $this->createAndGetFormWithTicketDestination(),
            config: new SLATTRFieldConfig(
                strategy: SLMFieldStrategy::FROM_TEMPLATE,
            ),
            expected_slas_ttr_id: $created_sla_ttr->getID()
        );
    }

    public function testSpecificSLATTR(): void
    {
        $this->login();
        $created_sla_ttr = $this->createItem(
            SLA::class,
            [
                'name'            => 'SLATTR',
                'type'            => SLM::TTR,
                'number_time'     => 1,
                'definition_time' => 'hour',
            ]
        );

        $this->checkSLATTRFieldConfiguration(
            form: $this->createAndGetFormWithTicketDestination(),
            config: new SLATTRFieldConfig(
                strategy: SLMFieldStrategy::SPECIFIC_VALUE,
                specific_slm_id: $created_sla_ttr->getID()
            ),
            expected_slas_ttr_id: $created_sla_ttr->getID()
        );
    }

    public function testSpecificSLATTRWithDefaultTemplateWithPredefinedField(): void
    {
        $this->login();
        $default_template = (new Ticket())->getITILTemplateToUse(
            entities_id: $_SESSION["glpiactive_entity"]
        );

        $created_sla_ttr = $this->createItem(
            SLA::class,
            [
                'name'            => 'SLATTR',
                'type'            => SLM::TTR,
                'number_time'     => 1,
                'definition_time' => 'hour',
            ]
        );
        $created_sla_ttr_for_template = $this->createItem(
            SLA::class,
            [
                'name'            => 'SLATTR',
                'type'            => SLM::TTR,
                'number_time'     => 1,
                'definition_time' => 'hour',
            ]
        );
        $this->createItem(
            TicketTemplatePredefinedField::class,
            [
                'tickettemplates_id' => $default_template->getID(),
                'num'                => 30,
                'value'              => $created_sla_ttr_for_template->getID(),
            ]
        );

        $this->checkSLATTRFieldConfiguration(
            form: $this->createAndGetFormWithTicketDestination(),
            config: new SLATTRFieldConfig(
                strategy: SLMFieldStrategy::SPECIFIC_VALUE,
                specific_slm_id: $created_sla_ttr->getID()
            ),
            expected_slas_ttr_id: $created_sla_ttr->getID()
        );
    }

    public function testSpecificDateAnswer(): void
    {
        $this->login('normal');

        $this->setCurrentTime('2026-01-01 10:00:00');

        $forms = [
            $this->createAndGetFormWithTicketDestination(),
            $this->createAndGetFormWithChangeDestination(),
            $this->createAndGetFormWithProblemDestination(),
        ];
        foreach ($forms as $form) {
            $this->checkSLATTRFieldConfiguration(
                form: $form,
                config: new SLATTRFieldConfig(
                    strategy: SLMFieldStrategy::SPECIFIC_DATE_ANSWER,
                    question_id: $this->getQuestionId($form, 'Date Question')
                ),
                answers: [
                    $this->getQuestionId($form, 'Date Question') => '2026-01-02',
                ],
                expected_ttr_date: '2026-01-02 00:00:00'
            );
        }
    }

    public function testSpecificDateTimeAnswer(): void
    {
        $this->login('normal');

        $this->setCurrentTime('2026-01-01 10:00:00');

        $forms = [
            $this->createAndGetFormWithTicketDestination(),
            $this->createAndGetFormWithChangeDestination(),
            $this->createAndGetFormWithProblemDestination(),
        ];
        foreach ($forms as $form) {
            $this->checkSLATTRFieldConfiguration(
                form: $form,
                config: new SLATTRFieldConfig(
                    strategy: SLMFieldStrategy::SPECIFIC_DATE_ANSWER,
                    question_id: $this->getQuestionId($form, 'Date and Time Question')
                ),
                answers: [
                    $this->getQuestionId($form, 'Date and Time Question') => '2026-01-02 12:34:56',
                ],
                expected_ttr_date: '2026-01-02 12:34:56'
            );
        }
    }

    public function testComputedDateFromFormSubmission(): void
    {
        $this->login('normal');

        $this->setCurrentTime('2026-01-01 10:00:00');

        $forms = [
            $this->createAndGetFormWithTicketDestination(),
            $this->createAndGetFormWithChangeDestination(),
            $this->createAndGetFormWithProblemDestination(),
        ];
        foreach ($forms as $form) {
            $this->checkSLATTRFieldConfiguration(
                form: $form,
                config: new SLATTRFieldConfig(
                    strategy: SLMFieldStrategy::COMPUTED_DATE_FROM_FORM_SUBMISSION,
                    time_offset: 2,
                    time_definition: 'day'
                ),
                expected_ttr_date: '2026-01-03 10:00:00'
            );
        }
    }

    public function testComputedDateFromSpecificDateAnswer(): void
    {
        $this->login('normal');

        $this->setCurrentTime('2026-01-01 10:00:00');

        $forms = [
            $this->createAndGetFormWithTicketDestination(),
            $this->createAndGetFormWithChangeDestination(),
            $this->createAndGetFormWithProblemDestination(),
        ];
        foreach ($forms as $form) {
            $this->checkSLATTRFieldConfiguration(
                form: $form,
                config: new SLATTRFieldConfig(
                    strategy: SLMFieldStrategy::COMPUTED_DATE_FROM_SPECIFIC_DATE_ANSWER,
                    question_id: $this->getQuestionId($form, 'Date Question'),
                    time_offset: 3,
                    time_definition: 'day'
                ),
                answers: [
                    $this->getQuestionId($form, 'Date Question') => '2026-01-05',
                ],
                expected_ttr_date: '2026-01-08 00:00:00'
            );
        }
    }

    public function testComputedDateFromSpecificDateTimeAnswer(): void
    {
        $this->login('normal');

        $this->setCurrentTime('2026-01-01 10:00:00');

        $forms = [
            $this->createAndGetFormWithTicketDestination(),
            $this->createAndGetFormWithChangeDestination(),
            $this->createAndGetFormWithProblemDestination(),
        ];
        foreach ($forms as $form) {
            $this->checkSLATTRFieldConfiguration(
                form: $form,
                config: new SLATTRFieldConfig(
                    strategy: SLMFieldStrategy::COMPUTED_DATE_FROM_SPECIFIC_DATE_ANSWER,
                    question_id: $this->getQuestionId($form, 'Date and Time Question'),
                    time_offset: 4,
                    time_definition: 'day'
                ),
                answers: [
                    $this->getQuestionId($form, 'Date and Time Question') => '2026-01-05 15:30:00',
                ],
                expected_ttr_date: '2026-01-09 15:30:00'
            );
        }
    }

    private function checkSLATTRFieldConfiguration(
        Form $form,
        SLATTRFieldConfig $config,
        array $answers = [],
        int $expected_slas_ttr_id = 0,
        ?string $expected_ttr_date = null,
    ): CommonITILObject {
        // Insert config
        $destinations = $form->getDestinations();
        $this->assertCount(1, $destinations);
        $destination = current($destinations);
        $this->updateItem(
            $destination::getType(),
            $destination->getId(),
            ['config' => [SLATTRField::getKey() => $config->jsonSerialize()]],
            ["config"],
        );

        // Submit form
        $answers_handler = AnswersHandler::getInstance();
        $answers = $answers_handler->saveAnswers(
            $form,
            $answers,
            getItemByTypeName(\User::class, TU_USER, true)
        );

        // Get created ticket
        $created_items = $answers->getCreatedItems();
        $this->assertCount(1, $created_items);
        $itil = current($created_items);

        // Check sla_id_ttr field
        if (isset($itil->fields['slas_id_ttr'])) {
            $this->assertEquals($expected_slas_ttr_id, $itil->fields['slas_id_ttr']);
        }

        // Check time_to_resolve field
        if ($expected_ttr_date !== null) {
            $this->assertEquals($expected_ttr_date, $itil->fields['time_to_resolve']);
        }

        // Return the created ticket to be able to check other fields
        return $itil;
    }

    private function createAndGetFormWithTicketDestination(): Form
    {
        $builder = new FormBuilder();
        $builder->addQuestion(
            name: 'Date Question',
            type: QuestionTypeDateTime::class,
            extra_data: json_encode(new QuestionTypeDateTimeExtraDataConfig(
                is_date_enabled: true,
                is_time_enabled: false
            ))
        );
        $builder->addQuestion(
            name: 'Date and Time Question',
            type: QuestionTypeDateTime::class,
            extra_data: json_encode(new QuestionTypeDateTimeExtraDataConfig(
                is_date_enabled: true,
                is_time_enabled: true
            ))
        );
        return $this->createForm($builder);
    }

    private function createAndGetFormWithChangeDestination(): Form
    {
        $builder = new FormBuilder();
        $builder->addQuestion(
            name: 'Date Question',
            type: QuestionTypeDateTime::class,
            extra_data: json_encode(new QuestionTypeDateTimeExtraDataConfig(
                is_date_enabled: true,
                is_time_enabled: false
            ))
        );
        $builder->addQuestion(
            name: 'Date and Time Question',
            type: QuestionTypeDateTime::class,
            extra_data: json_encode(new QuestionTypeDateTimeExtraDataConfig(
                is_date_enabled: true,
                is_time_enabled: true
            ))
        );
        $builder->setShouldInitDestinations(false);
        $builder->addDestination(FormDestinationChange::class, "Change");
        return $this->createForm($builder);
    }

    private function createAndGetFormWithProblemDestination(): Form
    {
        $builder = new FormBuilder();
        $builder->addQuestion(
            name: 'Date Question',
            type: QuestionTypeDateTime::class,
            extra_data: json_encode(new QuestionTypeDateTimeExtraDataConfig(
                is_date_enabled: true,
                is_time_enabled: false
            ))
        );
        $builder->addQuestion(
            name: 'Date and Time Question',
            type: QuestionTypeDateTime::class,
            extra_data: json_encode(new QuestionTypeDateTimeExtraDataConfig(
                is_date_enabled: true,
                is_time_enabled: true
            ))
        );
        $builder->setShouldInitDestinations(false);
        $builder->addDestination(FormDestinationChange::class, "Problem");
        return $this->createForm($builder);
    }

    #[Override]
    public static function provideConvertFieldConfigFromFormCreator(): iterable
    {
        yield 'SLA from template or none' => [
            'field_key'     => SLATTRField::getKey(),
            'fields_to_set' => [
                'sla_rule' => 1, // PluginFormcreatorAbstractItilTarget::SLA_RULE_NONE
            ],
            'field_config' => new SLATTRFieldConfig(
                strategy: SLMFieldStrategy::FROM_TEMPLATE
            ),
        ];

        yield 'Specific SLA' => [
            'field_key'     => SLATTRField::getKey(),
            'fields_to_set' => [
                'sla_rule'         => 2, // PluginFormcreatorAbstractItilTarget::SLA_RULE_SPECIFIC
                'sla_question_ttr' => fn(AbstractDestinationFieldTest $context) => $context->createItem(
                    SLA::class,
                    [
                        'name'            => '_test_sla_ttr',
                        'type'            => SLM::TTR,
                        'number_time'     => 1,
                        'definition_time' => 'hour',
                    ]
                )->getID(),
            ],
            'field_config' => fn($migration, $form): SLATTRFieldConfig => new SLATTRFieldConfig(
                strategy: SLMFieldStrategy::SPECIFIC_VALUE,
                specific_slm_id: getItemByTypeName(SLA::class, '_test_sla_ttr', true)
            ),
        ];

        yield 'Specific date answer' => [
            'field_key'     => SLATTRField::getKey(),
            'fields_to_set' => [
                'due_date_rule'     => 2, // PluginFormcreatorAbstractItilTarget::DUE_DATE_RULE_ANSWER
                'due_date_question' => 85, // Corresponds to 'Date question'
            ],
            'field_config' => fn($migration, $form): SLATTRFieldConfig => new SLATTRFieldConfig(
                strategy: SLMFieldStrategy::SPECIFIC_DATE_ANSWER,
                question_id: $migration->getMappedItemTarget('PluginFormcreatorQuestion', 85)['items_id']
                    ?? throw new \Exception("Question not found"),
            ),
        ];

        yield 'Computed date from form submission' => [
            'field_key'     => SLATTRField::getKey(),
            'fields_to_set' => [
                'due_date_rule'   => 3, // PluginFormcreatorAbstractItilTarget::DUE_DATE_RULE_TICKET
                'due_date_value'  => 4,
                'due_date_period' => 3, // PluginFormcreatorAbstractItilTarget::DUE_DATE_PERIOD_DAY
            ],
            'field_config' => new SLATTRFieldConfig(
                strategy: SLMFieldStrategy::COMPUTED_DATE_FROM_FORM_SUBMISSION,
                time_offset: 4,
                time_definition: 'day'
            ),
        ];

        yield 'Computed date from specific date answer' => [
            'field_key'     => SLATTRField::getKey(),
            'fields_to_set' => [
                'due_date_rule'     => 4, // PluginFormcreatorAbstractItilTarget::DUE_DATE_RULE_CALC
                'due_date_question' => 85, // Corresponds to 'Date question'
                'due_date_value'    => 5,
                'due_date_period'   => 3, // PluginFormcreatorAbstractItilTarget::DUE_DATE_PERIOD_DAY
            ],
            'field_config' => fn($migration, $form): SLATTRFieldConfig => new SLATTRFieldConfig(
                strategy: SLMFieldStrategy::COMPUTED_DATE_FROM_SPECIFIC_DATE_ANSWER,
                question_id: $migration->getMappedItemTarget('PluginFormcreatorQuestion', 85)['items_id']
                    ?? throw new \Exception("Question not found"),
                time_offset: 5,
                time_definition: 'day'
            ),
        ];
    }
}
