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
use GraphQL\Type\Definition\InterfaceType;
use GraphQL\Type\Definition\ListOfType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Definition\UnionType;
use LogicException;

class Types
{
    /**
     * Extra query complexity added for each selection of the `_permissions` field to account for having to load the full item to resolve the permissions.
     * For example `_permissions { view update delete purge restore }` would have a complexity of 8.
     * 3 (the inclusion of _permissions on its own) + 5 (1 for each sub-selection).
     */
    private const ITEM_PERMISSIONS_COMPLEXITY = 3;

    /** @var array<string, Type> */
    private static array $types = [];

    public static function load(string $type_name, string $api_version): Type
    {
        $type = match ($type_name) {
            'RFC3339DateTime' => DateTimeType::dateTime(),
            '_ItemPermissions' => self::getItemPermissionsObjectType(),
            '_CommonDBTM' => self::getCommonDBTMInterfaceType(),
            default => null,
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

    private static function getCommonDBTMInterfaceType(): InterfaceType
    {
        $type_name = "_CommonDBTM";
        if (!isset(self::$types[$type_name])) {
            self::$types[$type_name] = new InterfaceType([
                'name' => $type_name,
                'fields' => [
                    '_permissions' => [
                        'type' => self::getItemPermissionsObjectType(),
                    ],
                ],
            ]);
        }
        /** @phpstan-ignore-next-line */
        return self::$types[$type_name];
    }

    private static function getItemPermissionsObjectType(): ObjectType
    {
        $type_name = "_ItemPermissions";
        if (!isset(self::$types[$type_name])) {
            $fields = [];
            $fields['view'] = ['type' => Type::boolean()];
            $fields['update'] = ['type' => Type::boolean()];
            $fields['delete'] = ['type' => Type::boolean()];
            $fields['purge'] = ['type' => Type::boolean()];
            $fields['restore'] = ['type' => Type::boolean()];

            self::$types[$type_name] = new ObjectType([
                'name' => $type_name,
                'fields' => $fields,
                // Not backed by an OpenAPI schema. Resolve directly so the global resolver (which looks up the parent schema) is bypassed.
                'resolveField' => static fn($source, $args, $context, ResolveInfo $info) => $source[$info->fieldName] ?? null,
            ]);
        }
        /** @phpstan-ignore-next-line */
        return self::$types[$type_name];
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

        $interfaces = [];
        $itemtype = Doc\Schema::getItemtypeFromSchema($schema);

        static $item_permission_resolver = null;
        if ($item_permission_resolver === null) {
            $item_permission_resolver = new Resolvers\ItemPermissionsResolver();
        }

        // if the itemtype is CommonDBTM-derived, add the _CommonDBTM interface to the type's fields to allow clients to query for the _permissions field.
        if ($itemtype !== null && class_exists($itemtype) && is_subclass_of($itemtype, \CommonDBTM::class)) {
            $interfaces[] = static fn() => self::getCommonDBTMInterfaceType();
            // Adding the interface is not enough as the field is not automatically added to the type's fields. We need to add it explicitly.
            $fields['_permissions'] = static fn() => [
                'type' => self::load('_ItemPermissions', $api_version),
                // Not backed by the OpenAPI schema or the database. Excluded from the field selection used to load objects.
                'x-synthetic' => true,
                // Resolving this field requires loading a full copy of the item, so weigh it more heavily than a regular field (default is 1).
                'complexity' => static fn(int $children_complexity): int => $children_complexity + self::ITEM_PERMISSIONS_COMPLEXITY,
                'resolve' => static function ($source, $args, $context, ResolveInfo $info) use ($item_permission_resolver, $itemtype) {
                    // The _permissions field is not automatically resolved by the default field resolver. We need to resolve it manually.
                    if (isset($source['id']) && is_int($source['id'])) {
                        $deferred = $item_permission_resolver->resolve($itemtype, $source['id']);
                        if ($deferred !== null) {
                            return $deferred;
                        }
                    }
                    return null;
                },
            ];
        }

        $type_config = [
            'name' => $schema_name,
            'fields' => $fields,
            'interfaces' => $interfaces,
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
     * @return array{type: Type|ListOfType|ObjectType|callable}|null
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
        if (
            $graphql_type === Type::string()
            && isset($property['format'])
            && $property['format'] === Doc\Schema::FORMAT_STRING_DATE_TIME
        ) {
            $graphql_type = DateTimeType::dateTime();
        }
        if ($graphql_type !== null) {
            return ['type' => $graphql_type];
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
                return ['type' => new ListOfType($graphql_type)];
            }

            // Regular arrays
            $graphql_type = self::convertRESTPropertyToGraphQLType($items, $name, $prefix, $api_version);
            if ($graphql_type === null) {
                return null;
            }
            return ['type' => new ListOfType($graphql_type['type'])];
        }

        if ($type === Doc\Schema::TYPE_OBJECT) {
            $properties = $property['properties'];
            $fields = [];
            foreach ($properties as $prop_name => $prop_value) {
                $fields[$prop_name] = static fn() => self::convertRESTPropertyToGraphQLType($prop_value, $prop_name, $prefix, $api_version);
            }
            if (isset($property['x-full-schema'])) {
                $full_schema_name = $property['x-full-schema'];
                return [
                    'type' => static fn() => self::load($full_schema_name, $api_version),
                ];
            }
            return [
                'type' => new ObjectType([
                    'name' => "_{$prefix}_{$name}",
                    'fields' => $fields,
                ]),
            ];
        }
        return null;
    }
}
