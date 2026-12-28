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

namespace Glpi\Api\HL\GraphQL;

use Glpi\Api\HL\Doc as Doc;
use Glpi\Api\HL\GraphQL\Type\DateTimeType;
use Glpi\Api\HL\Schemas;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Definition\UnionType;
use LogicException;

class Types
{
    /** @var array<string, Type> */
    private static array $types = [];

    public static function load(string $type_name, string $api_version): Type
    {
        $type = match ($type_name) {
            'RFC3339DateTime' => DateTimeType::dateTime(),
            'IDValuePairInput' => self::getIDValuePairInputObjectType(),
            default => null
        };

        if ($type !== null) {
            return $type;
        }
        if (!isset(self::$types[$type_name])) {
            $schema = Schemas::getInstance($api_version)->getSchema($type_name);
            if ($schema === null) {
                throw new LogicException("Schema for type {$type_name} not found");
            }
            self::$types[$type_name] = self::convertRESTSchemaToGraphQLSchema($type_name, $schema, $api_version);
        }
        return self::$types[$type_name];
    }

    private static function getIDValuePairInputObjectType(): InputObjectType
    {
        if (!isset(self::$types['IDValuePairInput'])) {
            self::$types['IDValuePairInput'] = new InputObjectType([
                'name' => 'IDValuePairInput',
                'fields' => [
                    'id' => ['type' => Type::int()],
                    'value' => ['type' => Type::string()],
                ],
            ]);
        }
        /** @phpstan-ignore-next-line */
        return self::$types['IDValuePairInput'];
    }

    /**
     * @param string $schema_name
     * @param array<string, mixed> $schema
     * @param string $api_version
     * @return ObjectType|ListOfType<ObjectType>
     */
    private static function convertRESTSchemaToGraphQLSchema(string $schema_name, array $schema, string $api_version): ObjectType|ListOfType
    {
        $fields = [];
        $is_array_of_objects = $schema['type'] === Doc\Schema::TYPE_ARRAY && isset($schema['items']['properties']);
        if ($is_array_of_objects) {
            foreach ($schema['items']['properties'] as $name => $property) {
                $fields[$name] = static fn() => self::convertRESTPropertyToGraphQLType($property, $name, $schema_name, $api_version);
            }
        } else {
            foreach ($schema['properties'] as $name => $property) {
                $fields[$name] = static fn() => self::convertRESTPropertyToGraphQLType($property, $name, $schema_name, $api_version);
            }
        }
        $type_config = [
            'name' => $schema_name,
            'fields' => $fields,
        ];
        if (isset($schema['x-graphql-resolver'])) {
            $type_config['resolveField'] = $schema['x-graphql-resolver'];
        }
        return $is_array_of_objects ? new ListOfType(new ObjectType($type_config)) : new ObjectType($type_config);
    }

    /**
     * @param array<string, mixed> $property
     * @param string|null $name
     * @param string $prefix
     * @param string $api_version
     * @return array{type: Type|ListOfType|ObjectType|callable, args: array<string, mixed>, resolve?: callable}|null
     */
    private static function convertRESTPropertyToGraphQLType(array $property, ?string $name, string $prefix, string $api_version)
    {
        $type = $property['type'] ?? 'string';
        $graphql_type = match ($type) {
            Doc\Schema::TYPE_STRING => Type::string(),
            Doc\Schema::TYPE_INTEGER => Type::int(),
            Doc\Schema::TYPE_NUMBER => Type::float(),
            Doc\Schema::TYPE_BOOLEAN => Type::boolean(),
            default => null,
        };

        $field_config = ['args' => $property['x-graphql-args'] ?? []];
        // A field resolver takes precedence over the parent type's "resolveField"
        if (isset($property['x-graphql-resolver'])) {
            $field_config['resolve'] = $property['x-graphql-resolver'];
        }

        if (
            $graphql_type === Type::string()
            && isset($property['format'])
            && $property['format'] === Doc\Schema::FORMAT_STRING_DATE_TIME
        ) {
            $graphql_type = DateTimeType::dateTime();
        }
        if ($graphql_type !== null) {
            return ['type' => $graphql_type, ...$field_config];
        }

        // Handle array and object types
        if ($type === Doc\Schema::TYPE_ARRAY) {
            $items = $property['items'];

            // Unions
            if (isset($items['anyOf']) || isset($items['oneOf'])) {
                $type_list = array_map(
                    static fn($r) => str_replace('#/components/schemas/', '', $r),
                    array_column($items['anyOf'] ?? $items['oneOf'], '$ref')
                );
                // anyOf and oneOf could both use UnionType. Not sure there is a good way to properly say for oneOf that all items are the same type.
                $union_config = [
                    'name' => "_{$prefix}_{$name}",
                    'types' => static fn() => array_map(static fn($t) => self::load($t, $api_version), $type_list),
                    'resolveType' => static function ($value) use ($api_version): Type {
                        $t = $value;
                        return self::load($t['_tile_type'], $api_version);
                    },
                ];
                /** @phpstan-ignore-next-line */
                $graphql_type = new UnionType($union_config);
                // Register the union so the schema's type loader can find it by name. It is not a known REST schema,
                // and webonyx looks it up through the loader when resolving the concrete type of an item.
                self::$types[$union_config['name']] = $graphql_type;
                return ['type' => new ListOfType($graphql_type), ...$field_config];
            }

            // Regular arrays
            $graphql_type = self::convertRESTPropertyToGraphQLType($items, $name, $prefix, $api_version);
            if ($graphql_type === null) {
                return null;
            }
            return ['type' => new ListOfType($graphql_type['type']), ...$field_config];
        }

        if ($type === Doc\Schema::TYPE_OBJECT) {
            if (isset($property['x-full-schema'])) {
                $full_schema_name = $property['x-full-schema'];
                return [
                    'type' => static fn() => self::load($full_schema_name, $api_version),
                    ...$field_config,
                ];
            }
            $type_name = "_{$prefix}_{$name}";
            $fields = [];
            foreach ($property['properties'] as $prop_name => $prop_value) {
                // Prefix with the parent type name so that nested inline objects get unique names
                $fields[$prop_name] = static fn() => self::convertRESTPropertyToGraphQLType($prop_value, $prop_name, "{$prefix}_{$name}", $api_version);
            }
            $graphql_type = new ObjectType([
                'name' => $type_name,
                'fields' => $fields,
            ]);
            // Register the type so the schema's type loader can find it by name, as it is not a known REST schema.
            self::$types[$type_name] = $graphql_type;
            return ['type' => $graphql_type, ...$field_config];
        }
        return null;
    }
}
