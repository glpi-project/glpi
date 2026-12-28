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

use CommonDBTM;
use Entity;
use Glpi\Api\HL\APIException;
use Glpi\Api\HL\Doc as Doc;
use Glpi\Api\HL\GraphQL\Types;
use Glpi\Api\HL\Middleware\ResultFormatterMiddleware;
use Glpi\Api\HL\ResourceAccessor;
use Glpi\Api\HL\Route;
use Glpi\Api\HL\RouteVersion;
use Glpi\Api\HL\RSQL\RSQLException;
use Glpi\Api\HL\Search;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\Form\AccessControl\ControlType\AllowList;
use Glpi\Form\AccessControl\ControlType\DirectAccess;
use Glpi\Form\AccessControl\FormAccessControl;
use Glpi\Form\AccessControl\FormAccessControlManager;
use Glpi\Form\AccessControl\FormAccessParameters;
use Glpi\Form\AnswersHandler\AnswersHandler;
use Glpi\Form\Category;
use Glpi\Form\Condition\Engine;
use Glpi\Form\Condition\EngineInput;
use Glpi\Form\Condition\ValidationStrategy;
use Glpi\Form\Condition\VisibilityStrategy;
use Glpi\Form\DelegationData;
use Glpi\Form\Form;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionTypeActors;
use Glpi\Form\QuestionType\QuestionTypeCheckbox;
use Glpi\Form\QuestionType\QuestionTypeDropdown;
use Glpi\Form\QuestionType\QuestionTypeFile;
use Glpi\Form\QuestionType\QuestionTypeItem;
use Glpi\Form\QuestionType\QuestionTypesManager;
use Glpi\Form\QuestionType\QuestionTypeUserDevice;
use Glpi\Form\RenderLayout;
use Glpi\Form\Section;
use Glpi\Http\JSONResponse;
use Glpi\Http\Request;
use Glpi\Http\Response;
use GraphQL\Executor\Executor;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Group;
use Session;
use stdClass;
use Throwable;
use Ticket;

use function Safe\json_decode;
use function Safe\json_encode;

#[Route(path: '/Form', priority: 1, tags: ['Forms'])]
final class FormController extends AbstractController
{
    protected static function getRawKnownSchemas(): array
    {
        // Fix enums issues that ruin snapshot comparison tests
        $render_layouts = array_values(array_map(static fn($l) => $l->value, RenderLayout::cases()));
        $visibility_strategies = array_values(array_map(static fn($s) => $s->value, VisibilityStrategy::cases()));
        $validation_strategies = array_values(array_map(static fn($s) => $s->value, ValidationStrategy::cases()));
        $question_types = array_values(
            array_filter(
                array: array_map(static fn($t) => $t::class, QuestionTypesManager::getInstance()->getQuestionTypes()),
                callback: static fn($t) => !str_starts_with($t, 'GlpiPlugin\\Tester\\'),
            )
        );

        return [
            'Form' => [
                'type' => Doc\Schema::TYPE_OBJECT,
                'x-version-introduced' => '2.4.0',
                'x-itemtype' => Form::class,
                'x-graphql-resolver' => [self::class, 'graphQLResolveForms'],
                'x-rights-conditions' => [
                    'read' => static function () {
                        if (Session::haveRight(Form::$rightname, READ)) {
                            return true;
                        }

                        global $DB;

                        $criteria = [
                            'LEFT JOIN' => [
                                FormAccessControl::getTable() => [
                                    'ON' => [
                                        FormAccessControl::getTable() => Form::getForeignKeyField(),
                                        '_' => 'id', [
                                            'AND' => [
                                                FormAccessControl::getTable() . '.strategy' => AllowList::class,
                                                FormAccessControl::getTable() . '.is_active' => 1,
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            'WHERE' => [
                                'OR' => [],
                                '_.is_deleted' => 0,
                                '_.is_draft' => 0,
                                '_.is_active' => 1,
                            ],
                        ];
                        // JSON_CONTAINS per ID: JSON_OVERLAPS needs MariaDB 10.9+
                        $fn_config_contains = static fn(string $key, array $ids): array => array_map(
                            static fn($id) => QueryFunction::jsonContains(
                                FormAccessControl::getTable() . '.config',
                                new QueryExpression($DB::quoteValue(json_encode($id))),
                                '$.' . $key
                            ),
                            $ids
                        );
                        // same ancestor resolution as AllowList::isUserAllowedByGroup()
                        $groups = array_values(Group::getGroupsAncestorsIds(array_values($_SESSION['glpigroups'] ?? [])));
                        $criteria['WHERE']['OR'] = [
                            ...$fn_config_contains('user_ids', ['all', Session::getLoginUserID()]),
                            ...$fn_config_contains('group_ids', $groups),
                            ...$fn_config_contains('profile_ids', [$_SESSION['glpiactiveprofile']['id']]),
                        ];

                        return $criteria;
                    },
                ],
                'properties' => [
                    'id' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'readOnly' => true,
                    ],
                    'uuid' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'pattern' => Doc\Schema::PATTERN_UUIDV4,
                        'readOnly' => true,
                    ],
                    'entity' => self::getDropdownTypeSchema(class: Entity::class, full_schema: 'Entity'),
                    'is_recursive' => ['type' => Doc\Schema::TYPE_BOOLEAN, 'default' => false],
                    'is_active' => ['type' => Doc\Schema::TYPE_BOOLEAN, 'default' => false],
                    'is_deleted' => ['type' => Doc\Schema::TYPE_BOOLEAN, 'default' => false],
                    'is_draft' => ['type' => Doc\Schema::TYPE_BOOLEAN, 'default' => false],
                    'is_pinned' => ['type' => Doc\Schema::TYPE_BOOLEAN, 'default' => false],
                    'render_layout' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'enum' => $render_layouts,
                        'default' => RenderLayout::STEP_BY_STEP->value,
                    ],
                    'name' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                    'form_description' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'format' => Doc\Schema::FORMAT_STRING_HTML,
                        'x-field' => 'header',
                    ],
                    'service_catalog_description' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'format' => Doc\Schema::FORMAT_STRING_HTML,
                        'x-field' => 'description',
                    ],
                    'illustration' => ['type' => Doc\Schema::TYPE_STRING],
                    'category' => self::getDropdownTypeSchema(class: Category::class, full_schema: 'FormCategory'),
                    'usage_count' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'readOnly' => true,
                    ],
                    'submit_button_visibility_strategy' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'enum' => $visibility_strategies,
                        'default' => VisibilityStrategy::ALWAYS_VISIBLE->value,
                    ],
                    'submit_button_conditions' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'description' => <<<EOT
                            JSON encoded array of conditions to apply to the submit button.
                            The order of the conditions is important as it affects the evaluation with the logic_operator value.
                            Each condition will contain an `item_type` and an `item_uuid` field to specify the item the condition is based on and `value_operator` to specify the condition operator.
                            A `logic_operator` field can be set to specify how the condition should be evaluated with the next condition. If not set, it will default to "AND".
                            If the `value_operator` uses a value, a `value` field will also be present to specify the value to compare with.
EOT,
                    ],
                    'date_creation' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                    'date_mod' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                    'access_controls' => [
                        'type' => Doc\Schema::TYPE_ARRAY,
                        'items' => [
                            'type' => Doc\Schema::TYPE_OBJECT,
                            'x-full-schema' => 'FormAccessControl',
                            'x-join' => [
                                'table' => FormAccessControl::getTable(),
                                'fkey' => 'id',
                                'field' => Form::getForeignKeyField(),
                                'primary-property' => 'id',
                            ],
                            'properties' => [
                                'id' => [
                                    'type' => Doc\Schema::TYPE_INTEGER,
                                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                                    'readOnly' => true,
                                ],
                                'strategy' => [
                                    'type' => Doc\Schema::TYPE_STRING,
                                    'enum' => [
                                        AllowList::class,
                                        DirectAccess::class,
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'sections' => self::getChildrenTypeSchema(
                        parent_class: Form::class,
                        class: Section::class,
                        full_schema: 'FormSection',
                        graphql_only: true,
                    ),
                    'visibility' => [
                        'x-graphql-only' => true,
                        'x-graphql-args' => [
                            'answers' => [
                                'type' => static fn() => Type::listOf(Types::load('IDValuePairInput', '')),
                                'description' => 'Answers indexed by question ID. Values of questions expecting an object or multiple values (items, checkboxes, actors, etc) must be JSON encoded.',
                            ],
                        ],
                        'type' => Doc\Schema::TYPE_OBJECT,
                        'x-full-schema' => 'FormVisibility',
                        'x-graphql-resolver' => [self::class, 'graphQLResolveFormVisibility'],
                    ],
                ],
            ],
            'FormVisibility' => [
                'x-version-introduced' => '2.4.0',
                'x-graphql-no-query' => true,
                'x-graphql-only' => true,
                // Values are already computed, don't let the default resolvers try to load them from the database
                'x-graphql-resolver' => [Executor::class, 'defaultFieldResolver'],
                'type' => Doc\Schema::TYPE_OBJECT,
                'properties' => [
                    'form_visibility' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                    'sections_visibility' => [
                        'type' => Doc\Schema::TYPE_ARRAY,
                        'items' => [
                            'type' => Doc\Schema::TYPE_OBJECT,
                            'properties' => [
                                'id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                                'is_visible' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                            ],
                        ],
                    ],
                    'questions_visibility' => [
                        'type' => Doc\Schema::TYPE_ARRAY,
                        'items' => [
                            'type' => Doc\Schema::TYPE_OBJECT,
                            'properties' => [
                                'id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                                'is_visible' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                            ],
                        ],
                    ],
                    'comments_visibility' => [
                        'type' => Doc\Schema::TYPE_ARRAY,
                        'items' => [
                            'type' => Doc\Schema::TYPE_OBJECT,
                            'properties' => [
                                'id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                                'is_visible' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                            ],
                        ],
                    ],
                ],
            ],
            'FormCategory' => [
                'type' => Doc\Schema::TYPE_OBJECT,
                'x-version-introduced' => '2.4.0',
                'x-itemtype' => Category::class,
                'properties' => [
                    'id' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'readOnly' => true,
                    ],
                    'name' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                    'completename' => ['type' => Doc\Schema::TYPE_STRING, 'readOnly' => true],
                    'description' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_HTML],
                    'illustration' => ['type' => Doc\Schema::TYPE_STRING],
                    'parent' => self::getDropdownTypeSchema(class: Category::class, full_schema: 'FormCategory'),
                    'level' => ['type' => Doc\Schema::TYPE_INTEGER, 'readOnly' => true],
                    'comment' => ['type' => Doc\Schema::TYPE_STRING],
                ],
            ],
            'FormAccessControl' => [
                'type' => Doc\Schema::TYPE_OBJECT,
                'x-version-introduced' => '2.4.0',
                'x-graphql-no-query' => true,
                'x-itemtype' => FormAccessControl::class,
                'properties' => [
                    'id' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'readOnly' => true,
                    ],
                    'form' => self::getDropdownTypeSchema(class: Form::class, full_schema: 'Form'),
                    'strategy' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'enum' => [
                            AllowList::class,
                            DirectAccess::class,
                        ],
                    ],
                    'config' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'description' => <<<EOT
                            JSON encoded configuration for the access control strategy. The content of this field will depend on the strategy used.
                            DirectAccess strategy contains a `token` string and `allow_unauthenticated` boolean in its config.
                            AllowList strategy contains `user_ids`, `group_ids` and `profile_ids` array fields in its config where the values are IDs of the items or 'all' (for users only).
EOT,
                    ],
                    'is_active' => ['type' => Doc\Schema::TYPE_BOOLEAN, 'default' => false],
                ],
            ],
            'FormSection' => [
                'type' => Doc\Schema::TYPE_OBJECT,
                'x-version-introduced' => '2.4.0',
                'x-graphql-no-query' => true,
                'x-graphql-resolver' => [self::class, 'graphQLResolveFormSections'],
                'x-itemtype' => Section::class,
                'properties' => [
                    'id' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'readOnly' => true,
                    ],
                    'form' => self::getDropdownTypeSchema(class: Form::class, full_schema: 'Form'),
                    'uuid' => ['type' => Doc\Schema::TYPE_STRING, 'pattern' => Doc\Schema::PATTERN_UUIDV4, 'readOnly' => true],
                    'name' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255, 'default' => ''],
                    'description' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_HTML],
                    'rank' => ['type' => Doc\Schema::TYPE_INTEGER, 'default' => 0],
                    'visibility_strategy' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'enum' => $visibility_strategies,
                        'default' => VisibilityStrategy::ALWAYS_VISIBLE->value,
                    ],
                    'conditions' => ['type' => Doc\Schema::TYPE_STRING],
                    'questions' => self::getChildrenTypeSchema(
                        parent_class: Section::class,
                        class: Question::class,
                        full_schema: 'FormQuestion',
                        graphql_only: true,
                    ),
                ],
            ],
            'FormQuestion' => [
                'type' => Doc\Schema::TYPE_OBJECT,
                'x-version-introduced' => '2.4.0',
                'x-graphql-no-query' => true,
                'x-itemtype' => Question::class,
                'properties' => [
                    'id' => [
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'readOnly' => true,
                    ],
                    'section' => self::getDropdownTypeSchema(class: Section::class, full_schema: 'FormSection'),
                    'uuid' => ['type' => Doc\Schema::TYPE_STRING,  'pattern' => Doc\Schema::PATTERN_UUIDV4, 'readOnly' => true],
                    'name' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255, 'default' => ''],
                    'type' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'enum' => $question_types,
                    ],
                    'is_mandatory' =>  ['type' => Doc\Schema::TYPE_BOOLEAN, 'default' => false],
                    'vertical_rank' => ['type' => Doc\Schema::TYPE_INTEGER, 'default' => 0],
                    'horizontal_rank' => ['type' => Doc\Schema::TYPE_INTEGER, 'default' => 0],
                    'description' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_HTML],
                    'default_value' =>  ['type' => Doc\Schema::TYPE_STRING],
                    'extra_data' => ['type' => Doc\Schema::TYPE_STRING, 'description' => 'JSON encoded value'],
                    'visibility_strategy' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'enum' => $visibility_strategies,
                        'default' => VisibilityStrategy::ALWAYS_VISIBLE->value,
                    ],
                    'visibility_conditions' => ['type' => Doc\Schema::TYPE_STRING, 'x-field' => 'conditions'],
                    'validation_strategy' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'enum' => $validation_strategies,
                        'default' => ValidationStrategy::NO_VALIDATION->value,
                    ],
                    'validation_conditions' => ['type' => Doc\Schema::TYPE_STRING],
                ],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param string $parent_field Name of the dropdown property holding the parent (e.g. 'form')
     * @return array<int, list<array<string, mixed>>> Rows indexed by parent ID
     */
    private static function groupByParentId(array $rows, string $parent_field): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row[$parent_field]['id']][] = $row;
        }
        return $grouped;
    }

    /**
     * Load the forms with the given IDs, including the GraphQL-only children (sections, questions) that are part of the field selection.
     * Only forms the current user can read are returned.
     * @param string $api_version
     * @param list<int> $form_ids
     * @param array<string, mixed> $field_selection Field selection of the form (see ResolveInfo::getFieldSelection()) including at least one nested level.
     * @return array<int, array<string, mixed>> Forms indexed by ID
     * @throws APIException
     * @throws RSQLException
     */
    public static function getFormsByIdsForGraphQL(string $api_version, array $form_ids, array $field_selection): array
    {
        if ($form_ids === []) {
            return [];
        }
        $forms = self::getFormResults($api_version, ['filter' => 'id=in=(' . implode(',', $form_ids) . ')'])['results'];
        $forms = self::attachGraphQLChildren($api_version, $forms, $field_selection);
        return array_column($forms, null, 'id');
    }

    /**
     * "sections" are only available in GraphQL so they are fetched here (one query per level, not per parent).
     * @param string $api_version
     * @param list<array<string, mixed>> $forms
     * @param array<string, mixed> $field_selection
     * @return list<array<string, mixed>>
     */
    private static function attachGraphQLChildren(string $api_version, array $forms, array $field_selection): array
    {
        if (!($field_selection['sections'] ?? false) || $forms === []) {
            return $forms;
        }
        $sections = self::getFormSectionsResults($api_version, [
            'filter' => 'form.id=in=(' . implode(',', array_column($forms, 'id')) . ')',
        ])['results'];

        if (($field_selection['sections']['questions'] ?? false) && $sections !== []) {
            $questions = self::getFormQuestionsResults($api_version, [
                'filter' => 'section.id=in=(' . implode(',', array_column($sections, 'id')) . ')',
            ])['results'];
            $questions_by_section = self::groupByParentId($questions, 'section');
            foreach ($sections as $i => $section) {
                $sections[$i]['questions'] = $questions_by_section[$section['id']] ?? [];
            }
        }

        $sections_by_form = self::groupByParentId($sections, 'form');
        foreach ($forms as $i => $form) {
            $forms[$i]['sections'] = $sections_by_form[$form['id']] ?? [];
        }
        return $forms;
    }

    /**
     * @param mixed $source
     * @param array<string, mixed> $args
     * @param stdClass $context
     * @param ResolveInfo $info
     * @return mixed
     */
    public static function graphQLResolveForms(mixed $source, array $args, stdClass $context, ResolveInfo $info): mixed
    {
        if (!empty($source)) {
            return $source[$info->fieldName] ?? null;
        }
        if (isset($args['id'])) {
            // The REST search has no `id` param so convert it to an exact-ID scope. It is passed as a mandatory filter
            // so it is ANDed with (and cannot be widened by) any user supplied `filter`.
            $ids = array_map(intval(...), (array) $args['id']);
            $scope = count($ids) === 1 ? 'id==' . $ids[0] : 'id=in=(' . implode(',', $ids) . ')';
            $existing_scope = (string) ($args[Search::MANDATORY_FILTER_PARAM] ?? '');
            $args[Search::MANDATORY_FILTER_PARAM] = $existing_scope !== '' ? $existing_scope . ';' . $scope : $scope;
            unset($args['id']);
        }
        $results = self::getFormResults($context->api_version, $args);

        $results['results'] = self::attachGraphQLChildren($context->api_version, $results['results'], $info->getFieldSelection(1));

        if (!property_exists($context, 'pagination')) {
            $context->pagination = [];
        }
        $context->pagination[$info->path[0]] = [
            'start' => $results['start'],
            'limit' => $results['limit'],
            'total_count' => $results['total'],
        ];

        return $results['results'];
    }

    /**
     * @param mixed $source
     * @param array<string, mixed> $args
     * @param stdClass $context
     * @param ResolveInfo $info
     * @return mixed
     */
    public static function graphQLResolveFormSections(mixed $source, array $args, stdClass $context, ResolveInfo $info): mixed
    {
        if (!empty($source) && isset($source[$info->fieldName])) {
            return $source[$info->fieldName];
        }

        if ($info->fieldName === 'questions') {
            return self::getFormQuestionsResults($context->api_version, ['filter' => 'section.id==' . $source['id']])['results'];
        }

        return null;
    }

    /**
     * Convert string answers to the format expected by the condition engine and answers handler for each question type.
     * Only questions expecting structured values are decoded, so that a text answer which happens to be valid JSON is kept as is.
     *
     * @param array<mixed> $answers Answers indexed by question ID. Values which are not strings are kept as is.
     * @return array<mixed>
     */
    private static function decodeAnswers(Form $form, array $answers): array
    {
        if ($answers === []) {
            return [];
        }

        $decode_array = static fn(string $value): ?array => json_validate($value) && is_array($decoded = json_decode($value, true))
            ? $decoded
            : null;
        // For multiple values, a single value may be given without being wrapped in an array
        $to_array = static fn(string $value): array => $decode_array($value) ?? ($value === '' ? [] : [$value]);
        // Option keys may also be given as a comma separated list
        $to_options = static fn(string $value): array => $decode_array($value) ?? ($value === '' ? [] : explode(',', $value));

        $decoded_answers = $answers;
        foreach ($form->getQuestions() as $question_id => $question) {
            $value = $answers[$question_id] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $type = $question->getQuestionType();
            $decoded_answers[$question_id] = match (true) {
                // Object with "itemtype" and "items_id"
                $type instanceof QuestionTypeItem => $decode_array($value) ?? $value,
                // Array of option keys
                $type instanceof QuestionTypeCheckbox,
                $type instanceof QuestionTypeDropdown && $type->isMultipleDropdown($question) => $to_options($value),
                // Array of actors like "users_id-2"
                $type instanceof AbstractQuestionTypeActors => $to_array($value),
                // Array of devices like "Computer_1" only if multiple devices are allowed
                $type instanceof QuestionTypeUserDevice && $type->isMultipleDevices($question) => $to_array($value),
                default => $value,
            };
        }

        return $decoded_answers;
    }

    /**
     * @param array<string, mixed> $source The form
     * @param array<string, mixed> $args
     * @return array<string, mixed>|null
     */
    public static function graphQLResolveFormVisibility(array $source, array $args): ?array
    {
        $form = Form::getById($source['id']);
        if (!$form) {
            return null;
        }

        return self::computeFormVisibility($form, $args['answers'] ?? null);
    }

    /**
     * @param array<mixed>|null $answers List of current answers with "id" and "value" keys, or null to get the initial state based on the default values
     * @return array<string, mixed> Data matching the FormVisibility schema
     */
    private static function computeFormVisibility(Form $form, ?array $answers): array
    {
        $input = $answers === null
            ? EngineInput::fromForm($form)
            : new EngineInput(self::decodeAnswers($form, array_column($answers, 'value', 'id')));
        $visibility = (new Engine($form, $input))->computeVisibility()->jsonSerialize();

        $to_list = static fn(array $map): array => array_map(
            static fn(int $id, bool $is_visible) => ['id' => $id, 'is_visible' => $is_visible],
            array_keys($map),
            array_values($map),
        );

        return [
            'form_visibility'      => $visibility['form_visibility'],
            'sections_visibility'  => $to_list($visibility['sections_visibility']),
            'questions_visibility' => $to_list($visibility['questions_visibility']),
            'comments_visibility'  => $to_list($visibility['comments_visibility']),
        ];
    }

    /**
     * @param string $api_version
     * @param array<string, mixed> $params
     * @phpstan-return array{results: list<array<string, mixed>>, start: int, limit: int, total: int}
     * @throws APIException
     * @throws RSQLException
     */
    private static function getFormResults(string $api_version, array $params): array
    {
        $schema = self::getKnownSchemas($api_version)['Form'];
        $schema = ResourceAccessor::applyFieldReadRestrictions($schema);
        return Search::getSearchResultsBySchema($schema, $params);
    }

    /**
     * @param string $api_version
     * @param array<string, mixed> $params
     * @phpstan-return array{results: list<array<string, mixed>>, start: int, limit: int, total: int}
     * @throws APIException
     * @throws RSQLException
     */
    private static function getFormSectionsResults(string $api_version, array $params): array
    {
        $schema = self::getKnownSchemas($api_version)['FormSection'];
        $schema = ResourceAccessor::applyFieldReadRestrictions($schema);
        return Search::getSearchResultsBySchema($schema, $params);
    }

    /**
     * @param string $api_version
     * @param array<string, mixed> $params
     * @phpstan-return array{results: list<array<string, mixed>>, start: int, limit: int, total: int}
     * @throws APIException
     * @throws RSQLException
     */
    private static function getFormQuestionsResults(string $api_version, array $params): array
    {
        $schema = self::getKnownSchemas($api_version)['FormQuestion'];
        $schema = ResourceAccessor::applyFieldReadRestrictions($schema);
        return Search::getSearchResultsBySchema($schema, $params);
    }

    /**
     * Slimmer copy of ResourceAccessor::searchBySchema without the rights check.
     * Fully reliant on SQL restrictions.
     * @param Request $request
     * @param callable(string, array<string, mixed>): array{results: list<array<string, mixed>>, start: int, limit: int, total: int} $fn_get_results
     * @return Response
     */
    private function unsafeSearch(Request $request, callable $fn_get_results)
    {
        try {
            $results = $fn_get_results($this->getAPIVersion($request), $request->getParameters());
        } catch (RSQLException $e) {
            return new JSONResponse(AbstractController::getErrorResponseBody(AbstractController::ERROR_INVALID_PARAMETER, $e->getMessage(), $e->getDetails()), 400);
        } catch (APIException $e) {
            return new JSONResponse(AbstractController::getErrorResponseBody(AbstractController::ERROR_GENERIC, $e->getUserMessage(), $e->getDetails()), $e->getCode() ?: 400);
        } catch (Throwable $e) {
            $message = (new APIException())->getUserMessage();
            $detail = null;
            if ($_SESSION['glpi_use_mode'] === Session::DEBUG_MODE) {
                $detail = $e->getMessage();
            }
            return new JSONResponse(AbstractController::getErrorResponseBody(AbstractController::ERROR_GENERIC, $message, $detail), 500);
        }
        $has_more = $results['start'] + $results['limit'] < $results['total'];
        $end = max(0, ($results['start'] + $results['limit'] - 1));
        if ($end > $results['total']) {
            $end = $results['total'] - 1;
        }
        return new JSONResponse($results['results'], $has_more ? 206 : 200, [
            'Content-Range' => $results['start'] . '-' . $end . '/' . $results['total'],
        ]);
    }

    /**
     * Slimmer copy of ResourceAccessor::getOneBySchema without the rights check.
     * Fully reliant on SQL restrictions.
     * @param Request $request
     * @param callable(string, array<string, mixed>): array{results: list<array<string, mixed>>, start: int, limit: int, total: int} $fn_get_results
     * @param CommonDBTM $item Item of the requested type, used to apply request preconditions.
     * @return Response
     */
    private function unsafeGetOneResult(Request $request, callable $fn_get_results, CommonDBTM $item): Response
    {
        $request->setParameter('limit', 1);
        $request->setParameter('start', 0);
        try {
            $results = $fn_get_results($this->getAPIVersion($request), $request->getParameters());
        } catch (RSQLException $e) {
            return new JSONResponse(AbstractController::getErrorResponseBody(AbstractController::ERROR_INVALID_PARAMETER, $e->getMessage(), $e->getDetails()), 400);
        } catch (APIException $e) {
            return new JSONResponse(AbstractController::getErrorResponseBody(AbstractController::ERROR_GENERIC, $e->getUserMessage(), $e->getDetails()), $e->getCode() ?: 400);
        } catch (Throwable $e) {
            $message = (new APIException())->getUserMessage();
            $detail = null;
            if ($_SESSION['glpi_use_mode'] === Session::DEBUG_MODE) {
                $detail = $e->getMessage();
            }
            return new JSONResponse(AbstractController::getErrorResponseBody(AbstractController::ERROR_GENERIC, $message, $detail), 500);
        }
        if (count($results['results']) === 0) {
            return AbstractController::getNotFoundErrorResponse();
        }
        $precondition_response = ResourceAccessor::checkResultPreconditions($item, $results['results'][0]);
        if ($precondition_response !== null) {
            return $precondition_response;
        }
        return new JSONResponse($results['results'][0]);
    }

    /**
     * @param string $api_version The api version to use.
     * @param int $form_id The form ID to check.
     * @return bool
     * @throws APIException
     * @throws RSQLException
     */
    private function canReadForm(string $api_version, int $form_id): bool
    {
        $forms = self::getFormResults($api_version, ['filter' => 'id==' . $form_id, 'limit' => 1]);
        return $forms['results'] !== [];
    }

    /**
     * @param string $api_version The api version to use.
     * @param int $form_id The parent form ID from the URL.
     * @param int $section_id The section ID from the URL.
     * @return bool True if the section exists and belongs to the form.
     * @throws APIException
     * @throws RSQLException
     */
    private function sectionBelongsToForm(string $api_version, int $form_id, int $section_id): bool
    {
        $sections = self::getFormSectionsResults($api_version, ['filter' => "form.id=={$form_id};id=={$section_id}", 'limit' => 1]);
        return $sections['results'] !== [];
    }

    /**
     * @param string $api_version The api version to use.
     * @param int $section_id The parent section ID from the URL.
     * @param int $question_id The question ID from the URL.
     * @return bool True if the question exists and belongs to the section.
     * @throws APIException
     * @throws RSQLException
     */
    private function questionBelongsToSection(string $api_version, int $section_id, int $question_id): bool
    {
        $questions = self::getFormQuestionsResults($api_version, ['filter' => "section.id=={$section_id};id=={$question_id}", 'limit' => 1]);
        return $questions['results'] !== [];
    }

    #[Route(path: '/', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\SearchRoute(schema_name: 'Form')]
    public function searchForms(Request $request): Response
    {
        return $this->unsafeSearch($request, self::getFormResults(...));
    }

    #[Route(path: '/{id}', methods: ['GET'], requirements: [
        'id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\GetRoute(schema_name: 'Form')]
    public function getForm(Request $request): Response
    {
        $this->restrictSearch($request, 'id==' . $request->getAttribute('id'));
        return $this->unsafeGetOneResult($request, self::getFormResults(...), new Form());
    }

    #[Route(path: '/', methods: ['POST'])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\CreateRoute(schema_name: 'Form')]
    public function createForm(Request $request): Response
    {
        return ResourceAccessor::createBySchema(
            schema: $this->getKnownSchema('Form', $this->getAPIVersion($request)),
            request_params: $request->getParameters(),
            get_route: [self::class, 'getForm']
        );
    }

    #[Route(path: '/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\UpdateRoute(schema_name: 'Form')]
    public function updateForm(Request $request): Response
    {
        // Updates of forms have normal GLPI permissions so we can use the normal API methods here.
        return ResourceAccessor::updateBySchema(
            schema: $this->getKnownSchema('Form', $this->getAPIVersion($request)),
            request_attrs: $request->getAttributes(),
            request_params: $request->getParameters()
        );
    }

    #[Route(path: '/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\DeleteRoute(schema_name: 'Form')]
    public function deleteForm(Request $request): Response
    {
        return ResourceAccessor::deleteBySchema(
            schema: $this->getKnownSchema('Form', $this->getAPIVersion($request)),
            request_attrs: $request->getAttributes(),
            request_params: $request->getParameters()
        );
    }

    #[Route(path: '/{id}/Visibility', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\Route(
        description: 'Evaluate the visibility of the form, its sections, questions and comments',
        parameters: [
            new Doc\Parameter(
                name: 'answers',
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_ARRAY,
                    items: new Doc\Schema(
                        type: Doc\Schema::TYPE_OBJECT,
                        properties: [
                            'id' => new Doc\Schema(type: Doc\Schema::TYPE_INTEGER, format: Doc\Schema::FORMAT_INTEGER_INT64),
                            'value' => new Doc\Schema(type: Doc\Schema::TYPE_STRING),
                        ]
                    )
                ),
                description: 'Current answers indexed by question ID. Values of questions expecting an object or multiple values (items, checkboxes, actors, etc) must be JSON encoded. If not specified, the initial visibility based on the default values is returned.',
                location: Doc\Parameter::LOCATION_BODY,
            ),
        ],
        responses: [
            new Doc\Response(new Doc\SchemaReference('FormVisibility')),
        ]
    )]
    public function getFormVisibility(Request $request): Response
    {
        $form_id = (int) $request->getAttribute('id');
        $form = new Form();
        if (!$this->canReadForm($this->getAPIVersion($request), $form_id) || !$form->getFromDB($form_id)) {
            return self::getNotFoundErrorResponse();
        }

        $answers = $request->getParameter('answers');
        if ($answers !== null && !self::isAnswerList($answers)) {
            return self::getInvalidParametersErrorResponse(['invalid' => [['name' => 'answers']]]);
        }

        return new JSONResponse(self::computeFormVisibility($form, $answers));
    }

    private static function isAnswerList(mixed $answers): bool
    {
        return is_array($answers) && array_all(
            $answers,
            static fn($answer) => is_array($answer) && is_numeric($answer['id'] ?? null) && array_key_exists('value', $answer)
        );
    }

    // TODO Support anonymous submissions. This requires:
    //  - Storing Altcha challenges outside of the PHP session (AltchaManager), as API clients don't keep one, while keeping them expiring and single use.
    //  - Making the route public and verifying items can be created without a logged in user.
    //  - Considering rate limiting.
    #[Route(path: '/{id}/Answers', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\Route(
        description: 'Submit answers to a form and create the items configured in its destinations. Files are not supported.',
        parameters: [
            new Doc\Parameter(
                name: 'answers',
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_ARRAY,
                    items: new Doc\Schema(
                        type: Doc\Schema::TYPE_OBJECT,
                        properties: [
                            'id' => new Doc\Schema(type: Doc\Schema::TYPE_INTEGER, format: Doc\Schema::FORMAT_INTEGER_INT64),
                            'value' => new Doc\Schema(type: Doc\Schema::TYPE_STRING),
                        ]
                    )
                ),
                description: 'All answers indexed by question ID. Questions which are not specified are considered unanswered. Values of questions expecting an object or multiple values (items, checkboxes, actors, etc) must be JSON encoded.',
                location: Doc\Parameter::LOCATION_BODY,
                required: true,
            ),
            new Doc\Parameter(
                name: 'delegation_users_id',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER, format: Doc\Schema::FORMAT_INTEGER_INT64),
                description: 'ID of the user on whose behalf the form is submitted',
                location: Doc\Parameter::LOCATION_BODY,
            ),
            new Doc\Parameter(
                name: 'delegation_use_notification',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_BOOLEAN),
                location: Doc\Parameter::LOCATION_BODY,
            ),
            new Doc\Parameter(
                name: 'delegation_alternative_email',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_STRING),
                location: Doc\Parameter::LOCATION_BODY,
            ),
        ],
        responses: [
            new Doc\Response(
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_OBJECT,
                    properties: [
                        'id' => new Doc\Schema(type: Doc\Schema::TYPE_INTEGER, format: Doc\Schema::FORMAT_INTEGER_INT64),
                        'created_items' => new Doc\Schema(
                            type: Doc\Schema::TYPE_ARRAY,
                            items: new Doc\Schema(
                                type: Doc\Schema::TYPE_OBJECT,
                                properties: [
                                    'itemtype' => new Doc\Schema(type: Doc\Schema::TYPE_STRING),
                                    'id' => new Doc\Schema(type: Doc\Schema::TYPE_INTEGER, format: Doc\Schema::FORMAT_INTEGER_INT64),
                                    'name' => new Doc\Schema(type: Doc\Schema::TYPE_STRING),
                                ]
                            )
                        ),
                    ]
                ),
                status_code: 201,
            ),
        ]
    )]
    public function submitFormAnswers(Request $request): Response
    {
        $users_id = Session::getLoginUserID();
        if (!is_int($users_id)) {
            return self::getAccessDeniedErrorResponse();
        }

        $form = new Form();
        if (!$form->getFromDB((int) $request->getAttribute('id'))) {
            return self::getNotFoundErrorResponse();
        }

        // Same access policies as the web form
        if (Session::haveRight(Form::$rightname, READ)) {
            $access_parameters = new FormAccessParameters(bypass_restriction: true);
        } else {
            parse_str($request->getUri()->getQuery(), $url_parameters);
            $access_parameters = new FormAccessParameters(
                session_info: Session::getCurrentSessionInfo(),
                url_parameters: $url_parameters,
            );
        }
        if (!FormAccessControlManager::getInstance()->canAnswerForm($form, $access_parameters)) {
            return self::getAccessDeniedErrorResponse();
        }

        $answer_list = $request->getParameter('answers');
        if (!self::isAnswerList($answer_list)) {
            return self::getInvalidParametersErrorResponse(['invalid' => [['name' => 'answers']]]);
        }
        // TODO Decide if unspecified questions should use their default value. They are currently considered unanswered.
        $answers = self::decodeAnswers($form, array_column($answer_list, 'value', 'id'));

        // TODO Support file questions. QuestionTypeFile::prepareEndUserAnswer() expects files already uploaded to the
        //  temporary directory and reads their prefix from $_POST. Either stage multipart uploads for this flow or refactor
        //  the question type to receive the file details. The files must also be passed to saveAnswers() for the destinations.
        $questions = $form->getQuestions();
        foreach (array_keys($answers) as $question_id) {
            if (!isset($questions[$question_id]) || $questions[$question_id]->getQuestionType() instanceof QuestionTypeFile) {
                return self::getInvalidParametersErrorResponse(['invalid' => [[
                    'name' => 'answers',
                    'reason' => "Question $question_id is not part of the form or does not support submissions from the API",
                ],
                ],
                ]);
            }
        }

        $delegated_users_id = (int) $request->getParameter('delegation_users_id') ?: null;
        if ($delegated_users_id !== null && $delegated_users_id !== $users_id && !Ticket::canDelegateeCreateTicket($delegated_users_id)) {
            return self::getAccessDeniedErrorResponse();
        }
        $delegation = new DelegationData(
            $delegated_users_id,
            $delegated_users_id !== null
                ? filter_var($request->getParameter('delegation_use_notification'), FILTER_VALIDATE_BOOLEAN)
                : null,
            $request->getParameter('delegation_alternative_email') ?: null
        );

        try {
            $handler = AnswersHandler::getInstance();
            $validation = $handler->validateAnswers($form, $answers);
            if (!$validation->isValid()) {
                return new JSONResponse(self::getErrorResponseBody(
                    self::ERROR_INVALID_PARAMETER,
                    'One or more answers are invalid',
                    $validation->getErrors()
                ), 400);
            }

            $answers_set = $handler->saveAnswers(
                form: $form,
                answers: $handler->removeUnusedAnswers($form, $answers),
                users_id: $users_id,
                delegation: $delegation
            );
        } catch (Throwable $e) {
            global $PHPLOGGER;
            $PHPLOGGER->error(
                "Error submitting answers for form {$form->getID()}: {$e->getMessage()}",
                ['exception' => $e]
            );
            return new JSONResponse(self::getErrorResponseBody(self::ERROR_GENERIC, (new APIException())->getUserMessage()), 500);
        }

        $created_items = [];
        foreach ($answers_set->getCreatedItems() as $item) {
            if ($item->canViewItem()) {
                $created_items[] = [
                    'itemtype' => $item::class,
                    'id'       => $item->getID(),
                    'name'     => $item->getName(),
                ];
            }
        }

        return new JSONResponse(['id' => $answers_set->getID(), 'created_items' => $created_items], 201);
    }

    #[Route(path: '/{form_id}/Section', methods: ['GET'], requirements: [
        'form_id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\SearchRoute(schema_name: 'FormSection')]
    public function listFormSections(Request $request): Response
    {
        $form_id = $request->getAttribute('form_id');
        if (!$this->canReadForm($this->getAPIVersion($request), $form_id)) {
            return self::getNotFoundErrorResponse();
        }
        $this->restrictSearch($request, 'form.id==' . $form_id);

        return $this->unsafeSearch($request, self::getFormSectionsResults(...));
    }

    #[Route(path: '/{form_id}/Section/{id}', methods: ['GET'], requirements: [
        'form_id' => '\d+',
        'id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\GetRoute(schema_name: 'FormSection')]
    public function getFormSection(Request $request): Response
    {
        $form_id = $request->getAttribute('form_id');
        if (!$this->canReadForm($this->getAPIVersion($request), $form_id)) {
            return self::getNotFoundErrorResponse();
        }
        $this->restrictSearch($request, 'form.id==' . $form_id . ';id==' . $request->getAttribute('id'));
        return $this->unsafeGetOneResult($request, self::getFormSectionsResults(...), new Section());
    }

    #[Route(path: '/{form_id}/Section', methods: ['POST'], requirements: ['form_id' => '\d+'])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\CreateRoute(schema_name: 'FormSection')]
    public function createFormSection(Request $request): Response
    {
        if (!$this->canReadForm($this->getAPIVersion($request), $request->getAttribute('form_id'))) {
            return self::getNotFoundErrorResponse();
        }

        $request->setParameter('form', $request->getAttribute('form_id'));
        return ResourceAccessor::createBySchema(
            schema: $this->getKnownSchema('FormSection', $this->getAPIVersion($request)),
            request_params: $request->getParameters(),
            get_route: [self::class, 'getFormSection'],
            extra_get_route_params: [
                'mapped' => ['form_id' => $request->getAttribute('form_id')],
            ]
        );
    }

    #[Route(path: '/{form_id}/Section/{id}', methods: ['PATCH'], requirements: [
        'form_id' => '\d+',
        'id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\UpdateRoute(schema_name: 'FormSection')]
    public function updateFormSection(Request $request): Response
    {
        if (!$this->canReadForm($this->getAPIVersion($request), $request->getAttribute('form_id'))) {
            return self::getNotFoundErrorResponse();
        }
        if (!$this->sectionBelongsToForm($this->getAPIVersion($request), (int) $request->getAttribute('form_id'), (int) $request->getAttribute('id'))) {
            return self::getNotFoundErrorResponse();
        }

        return ResourceAccessor::updateBySchema(
            schema: $this->getKnownSchema('FormSection', $this->getAPIVersion($request)),
            request_attrs: $request->getAttributes(),
            request_params: $request->getParameters()
        );
    }

    #[Route(path: '/{form_id}/Section/{id}', methods: ['DELETE'], requirements: [
        'form_id' => '\d+',
        'id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\DeleteRoute(schema_name: 'FormSection')]
    public function deleteFormSection(Request $request): Response
    {
        if (!$this->canReadForm($this->getAPIVersion($request), $request->getAttribute('form_id'))) {
            return self::getNotFoundErrorResponse();
        }
        if (!$this->sectionBelongsToForm($this->getAPIVersion($request), (int) $request->getAttribute('form_id'), (int) $request->getAttribute('id'))) {
            return self::getNotFoundErrorResponse();
        }

        return ResourceAccessor::deleteBySchema(
            schema: $this->getKnownSchema('FormSection', $this->getAPIVersion($request)),
            request_attrs: $request->getAttributes(),
            request_params: $request->getParameters()
        );
    }

    #[Route(path: '/{form_id}/Section/{section_id}/Question', methods: ['GET'], requirements: [
        'form_id' => '\d+',
        'section_id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\SearchRoute(schema_name: 'FormQuestion')]
    public function listFormSectionQuestions(Request $request): Response
    {
        $form_id = $request->getAttribute('form_id');
        if (!$this->canReadForm($this->getAPIVersion($request), $form_id)) {
            return self::getNotFoundErrorResponse();
        }

        $sections = self::getFormSectionsResults($this->getAPIVersion($request), ['filter' => "form.id=={$form_id}"]);
        $section_ids = array_column($sections['results'], 'id');

        $section_id = (int) $request->getAttribute('section_id');
        if (!in_array($section_id, $section_ids, true)) {
            return self::getNotFoundErrorResponse();
        }

        $this->restrictSearch($request, 'section.id==' . $section_id);

        return $this->unsafeSearch($request, self::getFormQuestionsResults(...));
    }

    #[Route(path: '/{form_id}/Section/{section_id}/Question/{id}', methods: ['GET'], requirements: [
        'form_id' => '\d+',
        'section_id' => '\d+',
        'id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\GetRoute(schema_name: 'FormQuestion')]
    public function getFormSectionQuestion(Request $request): Response
    {
        $form_id = $request->getAttribute('form_id');
        if (!$this->canReadForm($this->getAPIVersion($request), $form_id)) {
            return self::getNotFoundErrorResponse();
        }

        $sections = self::getFormSectionsResults($this->getAPIVersion($request), ['filter' => "form.id=={$form_id}"]);
        $section_ids = array_column($sections['results'], 'id');

        $section_id = (int) $request->getAttribute('section_id');
        if (!in_array($section_id, $section_ids, true)) {
            return self::getNotFoundErrorResponse();
        }

        $this->restrictSearch($request, 'section.id==' . $section_id . ';id==' . $request->getAttribute('id'));

        return $this->unsafeGetOneResult($request, self::getFormQuestionsResults(...), new Question());
    }

    #[Route(path: '/{form_id}/Section/{section_id}/Question', methods: ['POST'], requirements: [
        'form_id' => '\d+',
        'section_id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\CreateRoute(schema_name: 'FormQuestion')]
    public function createFormSectionQuestion(Request $request): Response
    {
        if (!$this->canReadForm($this->getAPIVersion($request), $request->getAttribute('form_id'))) {
            return self::getNotFoundErrorResponse();
        }
        $sections = self::getFormSectionsResults($this->getAPIVersion($request), ['filter' => "form.id=={$request->getAttribute('form_id')}"]);
        $section_ids = array_column($sections['results'], 'id');
        if (!in_array((int) $request->getAttribute('section_id'), $section_ids, true)) {
            return self::getNotFoundErrorResponse();
        }

        $request->setParameter('section', $request->getAttribute('section_id'));
        return ResourceAccessor::createBySchema(
            schema: $this->getKnownSchema('FormQuestion', $this->getAPIVersion($request)),
            request_params: $request->getParameters(),
            get_route: [self::class, 'getFormSectionQuestion'],
            extra_get_route_params: [
                'mapped' => [
                    'form_id' => $request->getAttribute('form_id'),
                    'section_id' => $request->getAttribute('section_id'),
                ],
            ],
        );
    }

    #[Route(path: '/{form_id}/Section/{section_id}/Question/{id}', methods: ['PATCH'], requirements: [
        'form_id' => '\d+',
        'section_id' => '\d+',
        'id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\UpdateRoute(schema_name: 'FormQuestion')]
    public function updateFormSectionQuestion(Request $request): Response
    {
        if (!$this->canReadForm($this->getAPIVersion($request), $request->getAttribute('form_id'))) {
            return self::getNotFoundErrorResponse();
        }
        $sections = self::getFormSectionsResults($this->getAPIVersion($request), ['filter' => "form.id=={$request->getAttribute('form_id')}"]);
        $section_ids = array_column($sections['results'], 'id');
        if (!in_array((int) $request->getAttribute('section_id'), $section_ids, true)) {
            return self::getNotFoundErrorResponse();
        }
        if (!$this->questionBelongsToSection($this->getAPIVersion($request), (int) $request->getAttribute('section_id'), (int) $request->getAttribute('id'))) {
            return self::getNotFoundErrorResponse();
        }

        return ResourceAccessor::updateBySchema(
            schema: $this->getKnownSchema('FormQuestion', $this->getAPIVersion($request)),
            request_attrs: $request->getAttributes(),
            request_params: $request->getParameters()
        );
    }

    #[Route(path: '/{form_id}/Section/{section_id}/Question/{id}', methods: ['DELETE'], requirements: [
        'form_id' => '\d+',
        'section_id' => '\d+',
        'id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4.0')]
    #[Doc\DeleteRoute(schema_name: 'FormQuestion')]
    public function deleteFormSectionQuestion(Request $request): Response
    {
        if (!$this->canReadForm($this->getAPIVersion($request), $request->getAttribute('form_id'))) {
            return self::getNotFoundErrorResponse();
        }
        $sections = self::getFormSectionsResults($this->getAPIVersion($request), ['filter' => "form.id=={$request->getAttribute('form_id')}"]);
        $section_ids = array_column($sections['results'], 'id');
        if (!in_array((int) $request->getAttribute('section_id'), $section_ids, true)) {
            return self::getNotFoundErrorResponse();
        }
        if (!$this->questionBelongsToSection($this->getAPIVersion($request), (int) $request->getAttribute('section_id'), (int) $request->getAttribute('id'))) {
            return self::getNotFoundErrorResponse();
        }

        return ResourceAccessor::deleteBySchema(
            schema: $this->getKnownSchema('FormQuestion', $this->getAPIVersion($request)),
            request_attrs: $request->getAttributes(),
            request_params: $request->getParameters()
        );
    }
}
