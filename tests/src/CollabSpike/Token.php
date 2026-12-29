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

namespace Glpi\Tests\CollabSpike;

use GLPIKey;
use RuntimeException;

/**
 * P0.4 spike: collaboration token of ADR 0002.
 *
 * `base64url(JSON claims) . "." . base64url(HMAC-SHA-256 of the first part)`.
 * The signature covers the bytes received, never a re-encoded form, so no canonical JSON is needed.
 */
final class Token
{
    public const PURPOSE = 'collaboration';
    public const LIFETIME = 120;
    public const LEEWAY = 10;
    private const LABEL = 'glpi-knowbase-collaboration-token-v1';
    private const MAX_LENGTH = 2048;

    public function __construct(private readonly string $key) {}

    /** Key derived from the GLPI key: knowing it does not give the GLPI key. */
    public static function deriveKey(string $glpi_key): string
    {
        return hash_hkdf('sha256', $glpi_key, 32, self::LABEL);
    }

    public static function fromGlpiKey(?GLPIKey $glpi_key = null): self
    {
        $key = ($glpi_key ?? new GLPIKey())->get();
        if ($key === null) {
            throw new RuntimeException('No GLPI key');
        }
        return new self(self::deriveKey($key));
    }

    /** Dedicated file read by the resident relay (D27). It never holds the GLPI key. */
    public static function writeKeyFile(string $path, ?GLPIKey $glpi_key = null): void
    {
        $key = ($glpi_key ?? new GLPIKey())->get();
        $temporary = $path . '.' . bin2hex(random_bytes(4));
        touch($temporary);
        chmod($temporary, 0o600);
        file_put_contents($temporary, self::deriveKey($key));
        rename($temporary, $path);
    }

    public static function fromKeyFile(string $path): self
    {
        return new self(file_get_contents($path));
    }

    /** @param array<string, mixed> $claims */
    public function issue(array $claims, float $now): string
    {
        $claims += [
            'pur' => self::PURPOSE,
            'iat' => (int) $now,
            'exp' => (int) $now + self::LIFETIME,
            'jti' => bin2hex(random_bytes(8)),
        ];
        $body = self::encode(json_encode($claims, JSON_THROW_ON_ERROR));
        return $body . '.' . self::encode(hash_hmac('sha256', $body, $this->key, true));
    }

    /**
     * Checks that need neither GLPI nor the database: what the resident relay can do alone.
     *
     * @param array{protocol: int, article: int, language: string, room: int, tab: string} $expected
     * @return array{ok: true, claims: array<string, mixed>}|array{ok: false, code: string}
     */
    public function validate(string $token, array $expected, float $now): array
    {
        $fail = static fn(string $code): array => ['ok' => false, 'code' => $code];

        if (strlen($token) > self::MAX_LENGTH || preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return $fail('TOKEN_INVALID');
        }
        [$body, $signature] = explode('.', $token);
        if (!hash_equals(self::encode(hash_hmac('sha256', $body, $this->key, true)), $signature)) {
            return $fail('TOKEN_INVALID');
        }
        // From here the claims were written by GLPI.
        $claims = json_decode(self::decode($body), true);
        if (!is_array($claims) || ($claims['pur'] ?? null) !== self::PURPOSE) {
            return $fail('TOKEN_INVALID');
        }
        foreach (['uid', 'pid', 'art', 'room', 'gen', 'iat', 'exp', 'v'] as $integer) {
            if (!is_int($claims[$integer] ?? null)) {
                return $fail('TOKEN_INVALID');
            }
        }
        if ($claims['iat'] > $now + self::LEEWAY) {
            return $fail('TOKEN_INVALID');
        }
        if ($claims['exp'] + self::LEEWAY <= $now) {
            return $fail('TOKEN_EXPIRED');
        }
        if ($claims['v'] !== $expected['protocol']) {
            return $fail('PROTOCOL_MISMATCH');
        }
        if (
            $claims['art'] !== $expected['article']
            || ($claims['lang'] ?? null) !== $expected['language']
            || $claims['room'] !== $expected['room']
            || ($claims['tab'] ?? null) !== $expected['tab']
        ) {
            return $fail('TOKEN_INVALID');
        }
        return ['ok' => true, 'claims' => $claims];
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }
}
