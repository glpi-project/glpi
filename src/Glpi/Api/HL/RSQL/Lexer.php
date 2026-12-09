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

namespace Glpi\Api\HL\RSQL;

use function Safe\preg_match;

/**
 * Lexer to parse RSQL query (extension of FIQL) string into tokens.
 */
final class Lexer
{
    /** @var int Separator in an RSQL query denoting a logical AND. This is a semicolon in RSQL. */
    public const T_AND = 1;
    /** @var int Separator in an RSQL query denoting a logical OR. This is a colon in RSQL. */
    public const T_OR = 2;
    /** @var int Opening parenthesis denoting the start of a group (no preceding backslash and not part of a T_VALUE). */
    public const T_GROUP_OPEN = 3;
    /** @var int Closing parenthesis denoting the end of a group (no preceding backslash and not part of a T_VALUE). */
    public const T_GROUP_CLOSE = 4;
    /** @var int Part of an individual filter which indicates which property/field it is for.
     * For example, given a filter of model.name=like="test*", model.name is the property.
     */
    public const T_PROPERTY = 5;
    /** @var int Part of an individual filter which indicates the operator to use.
     * For example, given a filter of model.name=like="test*", =like= is the operator.
     * All operators start and end with an equals sign with zero or more a-z characters in between.
     */
    public const T_OPERATOR = 6;
    /** @var int Part of an individual filter which indicates the value to compare against.
     * For example, given a filter of model.name=like="test*", "test*" is the value.
     * The value may or may not be quoted with double or single quotes.
     */
    public const T_VALUE = 7;

    /**
     * @var int Token used when a value would be expected but not found.
     * This could indicate an incomplete filter, or it could simply be a normal occurance if the preceding operator is a unary operator (=isempty= for example).
     */
    public const T_UNSPECIFIED_VALUE = 8;

    public const CHAR_AND = ';';
    public const CHAR_OR = ',';
    public const CHAR_GROUP_OPEN = '(';
    public const CHAR_GROUP_CLOSE = ')';
    public const CHAR_ESCAPE = '\\';
    public const CHARS_PROPERTY = '/[a-zA-Z0-9_.]/';

    public const ESCAPEABLE_CHARS = [
        self::CHAR_AND,
        self::CHAR_OR,
        self::CHAR_GROUP_OPEN,
        self::CHAR_GROUP_CLOSE,
        self::CHAR_ESCAPE,
    ];

    private function __construct() {}

    /**
     * Tokenize an RSQL query string into an array of tokens.
     *
     * @param string $query The RSQL query string to tokenize.
     * @return array An array of tokens.
     * @throws RSQLException If the query string cannot be tokenized completely.
     */
    public static function tokenize(string $query): array
    {
        $tokens = [];
        $pos = 0;
        $buffer = '';
        $length = mb_strlen($query, 'UTF-8');
        $in_filter = false;
        $in_value = false;
        $fn_validate_pos = static function () use ($pos, $length): void {
            // Note: phpstan doesn't like this, it should probably be a dedicated method.
            if ($pos < 0 || $pos >= $length) { // @phpstan-ignore smaller.alwaysFalse
                // This case will probably never happen. An issue should be caught before now with a more specific error message.
                throw new RSQLException(
                    message: 'RSQL parser reached an invalid position while parsing the query string.',
                    user_message: __('Invalid RSQL query')
                );
            }
        };

        // Note: When parsing an individual filter, the property and value tokens need to be determined by looking for an operator.
        // Some facts to ease understanding and simplify the tokenization process:
        // Properties will never contain an equals sign. The characters will always be alphanumeric, underscore, or period.
        // Operators will always start and end with an equals sign. The characters in between will always be a-z or nothing.
        // Values MAY be quoted with double or single quotes. If they are quoted, the quotes will be the first and last characters.
        // Values may contain a parenthesis which should NOT be treated as a group open/close if the value is quoted or the parenthesis is escaped with a backslash.
        // If the operator is =in=, =out= or some other operator which takes a list of values, the value will be a comma-separated list of values inside parentheses.

        while ($pos < $length) {
            $char = mb_substr($query, $pos, 1, 'UTF-8');
            $prev_char = $pos - 1 >= 0 ? mb_substr($query, $pos - 1, 1, 'UTF-8') : null;
            $in_unary_operator = false;

            if (!$in_value && $char === self::CHAR_GROUP_OPEN && $prev_char !== self::CHAR_ESCAPE) {
                $tokens[] = [self::T_GROUP_OPEN, $char];
            } elseif (!$in_value && $char === self::CHAR_GROUP_CLOSE && $prev_char !== self::CHAR_ESCAPE) {
                $tokens[] = [self::T_GROUP_CLOSE, $char];
            } elseif (!$in_filter && $char === self::CHAR_AND) {
                $tokens[] = [self::T_AND, $char];
            } elseif (!$in_filter && $char === self::CHAR_OR) {
                $tokens[] = [self::T_OR, $char];
            } elseif (!$in_filter && preg_match(self::CHARS_PROPERTY, $char)) {
                $in_filter = true;
                $buffer .= $char;
                $nextChar = mb_substr($query, $pos + 1, 1, 'UTF-8');
                // Property should continue until a '=' or '!' (in the case of != operator) is found.
                while ($pos + 1 < $length && $nextChar !== '=' && $nextChar !== '!') {
                    $buffer .= mb_substr($query, ++$pos, 1, 'UTF-8');
                    $nextChar = mb_substr($query, $pos + 1, 1, 'UTF-8');
                }
                $tokens[] = [self::T_PROPERTY, $buffer];
                // Now the operator is started
                $pos++;
                $char = mb_substr($query, $pos, 1, 'UTF-8');
                if (empty($char) || ($char !== '=' && $char !== '!')) {
                    throw new RSQLException('', sprintf(__('RSQL query is missing an operator in filter for property "%1$s"'), $tokens[count($tokens) - 1][1]));
                }
                $fn_validate_pos();
                $buffer = $char;
                // Operator should continue until the next '=' is found.
                while ($pos + 1 < $length && mb_substr($query, $pos + 1, 1, 'UTF-8') !== '=') {
                    $buffer .= mb_substr($query, ++$pos, 1, 'UTF-8');
                }
                $nextChar = mb_substr($query, $pos + 1, 1, 'UTF-8');
                if (empty($nextChar) || $nextChar !== '=') {
                    throw new RSQLException('', sprintf(__('RSQL query has an incomplete operator in filter for property "%1$s"'), $tokens[count($tokens) - 1][1]));
                }
                $buffer .= '=';
                if (Parser::isOperatorUnary($buffer)) {
                    $in_unary_operator = true;
                }
                $tokens[] = [self::T_OPERATOR, $buffer];
                // Now the value is started
                $buffer = '';
                $pos += 2;
                $fn_validate_pos();
                if ($in_unary_operator) {
                    $tokens[] = [self::T_UNSPECIFIED_VALUE, ''];
                    $in_filter = false;
                    continue;
                }
                $in_value = true;
                $is_escaped = false;
                $char = mb_substr($query, $pos, 1, 'UTF-8');
                if ($char === '' || $char === self::CHAR_AND || $char === self::CHAR_OR) {
                    $tokens[] = [self::T_UNSPECIFIED_VALUE, ''];
                    if ($char === '') {
                        // End of string reached
                        break;
                    } else {
                        // Probably a filter without a value in the middle of the query. Continue parsing assuming the start of a new filter (an operator).
                        $in_filter = false;
                        continue;
                    }
                }
                // If the current char is ', ", or (, then the value continues until the matching closing quote or parenthesis is found.
                // When matching, we ignore escaped quotes and parenthesis.
                $starting_char = $char;
                $expected_ending_char = null;
                if ($char !== self::CHAR_ESCAPE) {
                    $buffer = $char;
                } else {
                    $is_escaped = true;
                }
                if (in_array($starting_char, ['(', '"', '\''])) {
                    $expected_ending_char = $starting_char === '(' ? ')' : $starting_char;
                } else {
                    // We have no starting quote or parenthesis, so the value continues until an unescaped comma, unescaped semicolon, unescaped close parenthesis, or end of string is found.
                }

                while ($pos + 1 < $length) {
                    $char = mb_substr($query, ++$pos, 1, 'UTF-8');
                    if (!$is_escaped && $char === self::CHAR_ESCAPE) {
                        $is_escaped = true;
                    } elseif (!$is_escaped && $expected_ending_char !== null && $char === $expected_ending_char) {
                        // If the current char is the expected ending char, then the value is complete.
                        $buffer .= $char;
                        $tokens[] = [self::T_VALUE, $buffer];
                        $buffer = '';
                        $in_filter = false;
                        $in_value = false;
                        break;
                    } elseif (!$is_escaped && $expected_ending_char === null && in_array($char, [self::CHAR_AND, self::CHAR_OR, self::CHAR_GROUP_CLOSE])) {
                        // If the current char is a comma, semicolon, or close parenthesis, then the value is complete.
                        $tokens[] = [self::T_VALUE, $buffer];
                        $buffer = '';
                        $in_filter = false;
                        $in_value = false;
                        $pos--;
                        break;
                    } else {
                        if ($is_escaped && !in_array($char, self::ESCAPEABLE_CHARS, true)) {
                            $buffer .= self::CHAR_ESCAPE;
                        }
                        $buffer .= $char;
                        $is_escaped = false;
                    }
                }
                if ($buffer !== '') {
                    $tokens[] = [self::T_VALUE, $buffer];
                    $buffer = '';
                } elseif ($tokens[count($tokens) - 1][0] === self::T_OPERATOR) {
                    $tokens[] = [self::T_UNSPECIFIED_VALUE, ''];
                }
            }
            $pos++;
        }
        // Groups must be properly nested: a group cannot be closed before it is opened, and every opened group must be closed.
        // Counting only the tokens would let a filter like `a),(b` close the parenthesis the search engine puts around it.
        $group_depth = 0;
        foreach ($tokens as $token) {
            if ($token[0] === self::T_GROUP_OPEN) {
                $group_depth++;
            } elseif ($token[0] === self::T_GROUP_CLOSE) {
                $group_depth--;
                if ($group_depth < 0) {
                    break;
                }
            }
        }
        if ($group_depth !== 0) {
            throw new RSQLException('', __('RSQL query has one or more unclosed groups'));
        }
        return $tokens;
    }
}
