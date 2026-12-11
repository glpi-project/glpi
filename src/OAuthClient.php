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

use Glpi\Application\View\TemplateRenderer;
use Glpi\OAuth\AccessTokenRepository;
use Glpi\OAuth\AuthCodeRepository;
use Glpi\OAuth\RefreshTokenRepository;
use Glpi\OAuth\Server;

use function Safe\json_decode;
use function Safe\json_encode;

final class OAuthClient extends CommonDBTM
{
    public static $rightname = 'oauth_client';

    public static $undisclosedFields = [
        'secret',
    ];

    public static function getTypeName($nb = 0)
    {
        return _n('OAuth client', 'OAuth clients', $nb);
    }

    public static function getSectorizedDetails(): array
    {
        return ['config', self::class];
    }

    public static function getIcon()
    {
        return 'ti ti-key';
    }

    public function showForm($ID, array $options = [])
    {
        TemplateRenderer::getInstance()->display('pages/setup/oauthclient.html.twig', [
            'item' => $this,
            'params' => $options,
            'allowed_scopes' => Server::getAllowedScopes(),
        ]);
        return true;
    }

    public function rawSearchOptions()
    {
        $opts = [];

        $opts[] = [
            'id' => 'common',
            'name' => self::getTypeName(1),
        ];
        $opts[] = [
            'id' => 1,
            'table' => self::getTable(),
            'field' => 'name',
            'name' => __('Name'),
            'datatype' => 'itemlink',
        ];
        $opts[] = [
            'id'                 => '2',
            'table'              => $this->getTable(),
            'field'              => 'id',
            'name'               => __('ID'),
            'massiveaction'      => false, // implicit field is id
            'datatype'           => 'number',
        ];

        $opts[] = [
            'id' => '3',
            'table' => self::getTable(),
            'field' => 'identifier',
            'name' => __('Client ID'),
            'datatype' => 'itemlink',
        ];

        $opts[] = [
            'id' => '4',
            'table' => self::getTable(),
            'field' => 'is_active',
            'name' => __('Active'),
            'datatype' => 'bool',
        ];

        $opts[] = [
            'id' => '5',
            'table' => self::getTable(),
            'field' => 'is_confidential',
            'name' => __('Confidential'),
            'datatype' => 'bool',
        ];

        return $opts;
    }

    /**
     * @return string
     * @throws Exception
     */
    public static function getNewIDOrSecret()
    {
        return bin2hex(random_bytes(Server::ID_SECRET_LENGTH_BYTES));
    }

    public function prepareInputForAdd($input)
    {
        if (array_key_exists('allowed_ips', $input) && !$this->validateAllowedIPs($input['allowed_ips'])) {
            Session::addMessageAfterRedirect(
                msg: __s('Invalid IP address or CIDR range'),
                message_type: ERROR
            );
            return false;
        }
        $grants = $this->normalizeGrants($input['grants'] ?? []);
        if ($grants === null) {
            Session::addMessageAfterRedirect(
                msg: __s('Invalid grants'),
                message_type: ERROR
            );
            return false;
        }
        if (!$this->validateGrantsForClientType((bool) ($input['is_confidential'] ?? 1), $grants)) {
            Session::addMessageAfterRedirect(
                msg: __s('Public clients may only use the authorization code grant'),
                message_type: ERROR
            );
            return false;
        }
        $key = new GLPIKey();
        $input['identifier'] = self::getNewIDOrSecret();
        $input['secret'] = $key->encrypt(self::getNewIDOrSecret());

        $input['grants'] = json_encode($grants);
        $input['scopes'] = json_encode(empty($input['scopes']) ? [] : $input['scopes']);

        if (empty($input['redirect_uri'])) {
            $input['redirect_uri'] = ['/api.php/oauth2/redirection'];
        }
        $input['redirect_uri'] = json_encode($input['redirect_uri']);

        return $input;
    }

    public function prepareInputForUpdate($input)
    {
        if (array_key_exists('allowed_ips', $input) && !$this->validateAllowedIPs($input['allowed_ips'])) {
            Session::addMessageAfterRedirect(
                msg: __s('Invalid IP address or CIDR range'),
                message_type: ERROR
            );
            return false;
        }
        $is_confidential = (bool) ($input['is_confidential'] ?? $this->fields['is_confidential'] ?? 1);
        $grants = $this->normalizeGrants($input['grants'] ?? $this->fields['grants'] ?? []);
        if ($grants === null) {
            Session::addMessageAfterRedirect(
                msg: __s('Invalid grants'),
                message_type: ERROR
            );
            return false;
        }
        if (!$this->validateGrantsForClientType($is_confidential, $grants)) {
            Session::addMessageAfterRedirect(
                msg: __s('Public clients may only use the authorization code grant'),
                message_type: ERROR
            );
            return false;
        }
        $key = new GLPIKey();
        if (isset($input['secret'])) {
            $input['secret'] = $key->encrypt($input['secret']);
        }
        if (isset($input['grants'])) {
            $input['grants'] = json_encode($grants);
        }
        if (isset($input['scopes'])) {
            $input['scopes'] = json_encode(empty($input['scopes']) ? [] : $input['scopes']);
        }
        $input['redirect_uri'] = json_encode($input['redirect_uri'] ?? []);

        return $input;
    }

    /**
     * Normalize grants input (array or JSON-encoded array, empty string meaning none) to a list of strings.
     * @param mixed $grants
     * @return string[]|null Null if the input is malformed
     */
    private function normalizeGrants(mixed $grants): ?array
    {
        if ($grants === null || $grants === '') {
            // An empty multiple select is submitted as an empty string
            return [];
        }
        if (is_string($grants)) {
            try {
                $grants = json_decode($grants, true);
            } catch (JsonException) {
                return null;
            }
        }
        if (!is_array($grants) || !array_is_list($grants) || array_filter($grants, static fn($grant) => !is_string($grant)) !== []) {
            return null;
        }
        return $grants;
    }

    /**
     * Ensure public (non-confidential) clients only use grants that do not rely on a client secret.
     * Public clients must use the authorization code grant with PKCE.
     * @param bool $is_confidential
     * @param string[] $grants Normalized grants
     * @return bool
     */
    private function validateGrantsForClientType(bool $is_confidential, array $grants): bool
    {
        return $is_confidential || array_diff($grants, ['authorization_code']) === [];
    }

    /**
     * Ensure the allowed IPs input is a comma-separated list of valid IP addresses or CIDR ranges.
     * @param string|null $allowed_ips
     * @return bool
     */
    private function validateAllowedIPs(?string $allowed_ips)
    {
        if (empty($allowed_ips)) {
            return true;
        }
        $allowed_ip_array = array_map('trim', explode(',', $allowed_ips));
        foreach ($allowed_ip_array as $allowed_ip) {
            $ipv6 = str_contains($allowed_ip, ':');
            $max_mask = $ipv6 ? 128 : 32;
            if (str_contains($allowed_ip, '/')) {
                [$ip, $mask] = explode('/', $allowed_ip);
                if (filter_var($mask, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max_mask]]) === false) {
                    return false;
                }
            } else {
                $ip = $allowed_ip;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6) === false) {
                return false;
            }
        }
        return true;
    }

    public function post_getFromDB()
    {
        if (isset($this->fields['grants'])) {
            $this->fields['grants'] = json_decode($this->fields['grants'], true);
        }
        if (isset($this->fields['scopes'])) {
            $this->fields['scopes'] = json_decode($this->fields['scopes'], true);
        }
        $this->fields['redirect_uri'] = json_decode($this->fields['redirect_uri'], true);
    }

    public function post_updateItem($history = true)
    {
        if (in_array('is_confidential', $this->updates, true)) {
            // Codes issued under the previous client type must not be redeemable under the new one
            (new AuthCodeRepository())->revokeByClient($this->fields['identifier']);
        }
        parent::post_updateItem($history);
    }

    public function cleanDBonPurge(): void
    {
        $identifier = $this->fields['identifier'] ?? '';

        (new RefreshTokenRepository())->revokeByClient($identifier);
        (new AccessTokenRepository())->revokeByClient($identifier);
        (new AuthCodeRepository())->revokeByClient($identifier);
    }

    public function post_getEmpty()
    {
        $this->fields['grants'] = [];
        $this->fields['scopes'] = [];
    }
}
