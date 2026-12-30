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

namespace Glpi\Security;

use Auth;
use DateInterval;
use DeviceDetector\DeviceDetector;
use Glpi\Application\Environment;
use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryIdentifier;
use Glpi\DBAL\QueryUnion;
use Glpi\Debug\Profiler;
use Glpi\Error\ErrorHandler;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\OAuth\Server;
use Glpi\Toolbox\IPUtilities;
use JsonException;
use Log;
use RuntimeException;
use Safe\Exceptions\NetworkException;
use Session;
use Throwable;
use User;

use function Safe\ini_get;
use function Safe\json_decode;
use function Safe\parse_url;
use function Safe\preg_split;
use function Safe\session_id;
use function Safe\session_save_path;
use function Safe\strtotime;
use function Safe\unlink;
use function Safe\unpack;

/**
 * @phpstan-type SessionFilterCriteria array{user?: string, status?: 'all'|'active', type?: 'all'|'web'|'api', authtype?: 'all'|integer, ip?: string, date?: list{string, string}}
 */
final class SessionTracker
{
    public const REVOKE_REASON_USER = 'user';
    public const REVOKE_REASON_ADMIN = 'admin';
    public const REVOKE_REASON_EXPIRED = 'expired';

    private const AGENT_BROWSER_ICONS = [
        'chrome' => 'ti ti-brand-chrome',
        'firefox' => 'ti ti-brand-firefox',
        'edge' => 'ti ti-brand-edge',
        'safari' => 'ti ti-brand-safari',
        'opera' => 'ti ti-brand-opera',
    ];

    /**
     * Redis connections used to delete sessions, indexed by their connection settings.
     *
     * @var array<string, \Redis>
     */
    private static array $redis_connections = [];

    /**
     * Checks if the given login session UID corresponds to a known active session.
     * @param string $login_session_uid
     * @return bool
     */
    public static function isSessionValid(string $login_session_uid): bool
    {
        global $DB;

        $it = $DB->request([
            'SELECT' => ['id'],
            'FROM' => 'glpi_users_sessions',
            'WHERE' => ['login_session_uid' => $login_session_uid],
            'LIMIT' => 1,
        ]);
        return $it->count() > 0;
    }

    /**
     * Get the authentication method that opened the given login session.
     *
     * A session restored from a "remember me" cookie reuses the login session UID of the
     * original login, whose record keeps the original authentication method.
     *
     * @return int The {@link Auth} type, or {@link Auth::NOT_YET_AUTHENTIFIED} if unknown
     */
    public static function getLoginSessionAuthType(string $login_session_uid, int $users_id): int
    {
        global $DB;

        $row = $DB->request([
            'SELECT' => ['auth_type'],
            'FROM' => 'glpi_users_sessions',
            'WHERE' => [
                'login_session_uid' => $login_session_uid,
                'users_id'          => $users_id,
            ],
            'LIMIT' => 1,
        ])->current();

        return (int) ($row['auth_type'] ?? Auth::NOT_YET_AUTHENTIFIED);
    }

    /**
     * Record the new session to the database or update an existing one if the PHP session was just regenerated.
     * @param Auth $auth
     * @return bool true on success, false on failure. If false is returned, the session should be destroyed and the authentication process should be aborted.
     * @internal
     */
    public static function recordNewSession(Auth $auth): bool
    {
        global $DB;

        $ip = IPUtilities::getClientIP();
        if (isCommandLine() && Environment::get() !== Environment::TESTING) {
            // Do not record sessions for command line requests.
            return true;
        } elseif (isCommandLine()) {
            $ip = '::1';
        }

        if ($ip === null) {
            // The client IP is required to record the session.
            return false;
        }

        $it = $DB->request([
            'SELECT' => ['id'],
            'FROM' => 'glpi_users_sessions',
            'WHERE' => ['login_session_uid' => Session::getLoginSessionUID()],
            'LIMIT' => 1,
        ]);

        $session_exists = $it->count() > 0;
        if ($DB->isReplica()) {
            // Sessions cannot be recorded when connected to a read-only replica.
            // Only allow sessions that are already known (e.g. restored from a "remember me" cookie),
            // as other ones would be considered as invalid on the next request.
            return $session_exists;
        }
        if ($session_exists) {
            $DB->update('glpi_users_sessions', [
                'users_id' => $_SESSION['glpiID'],
                'session_file' => 'sess_' . session_id(),
                'ip_address' => $ip, // Update IP in case it changed (mobile users, VPNs, etc)
                'user_agent' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512),
                'last_activity_at' => Session::getCurrentTime(),
            ], ['login_session_uid' => Session::getLoginSessionUID()]);
            return true;
        }

        try {
            $DB->insert('glpi_users_sessions', [
                'users_id' => $_SESSION['glpiID'],
                'login_session_uid' => Session::getLoginSessionUID(),
                'session_file' => 'sess_' . session_id(),
                'ip_address' => $ip,
                'user_agent' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512),
                'auth_type' => $auth->getAuthType(),
                'created_at' => Session::getCurrentTime(),
                'last_activity_at' => Session::getCurrentTime(),
            ]);
            $DB->insert('glpi_users_sessionhistories', [
                'users_id' => $_SESSION['glpiID'],
                'login_session_uid' => Session::getLoginSessionUID(),
                'ip_address' => $ip,
                'user_agent' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512),
                'auth_type' => $auth->getAuthType(),
                'logged_in_at' => Session::getCurrentTime(),
            ]);
        } catch (RuntimeException $e) {
            ErrorHandler::logCaughtException($e);
            return false;
        }
        return true;
    }

    /**
     * Updates the last activity timestamp of the current login session.
     * @return void
     * @internal
     */
    public static function updateLastSessionActivity(): void
    {
        global $DB;

        if (
            $DB->isReplica()
            || session_status() !== PHP_SESSION_ACTIVE
            || Session::getLoginSessionUID() === null
        ) {
            return;
        }

        try {
            $DB->update('glpi_users_sessions', ['last_activity_at' => date('Y-m-d H:i:s')], ['login_session_uid' => Session::getLoginSessionUID()]);
        } catch (RuntimeException $e) {
            // Tracking the session activity must never make the request fail.
            ErrorHandler::logCaughtException($e);
        }
    }

    /**
     * Revokes a session by a login session UID. If the reason is 'admin', the current user must have admin rights or be the owner of the session to revoke it.
     * @param string $login_session_uid
     * @param string $reason
     * @phpstan-param self::REVOKE_REASON_* $reason
     * @return void
     * @throws AccessDeniedHttpException
     */
    public static function revokeSession(string $login_session_uid, string $reason): void
    {
        global $DB, $CFG_GLPI;

        if ($DB->isReplica() && $reason !== self::REVOKE_REASON_USER) {
            // Sessions cannot be revoked when connected to a read-only replica.
            // Only the logout of the current user is permitted, as it does not require the database to be updated.
            $exception = new AccessDeniedHttpException();
            $exception->setMessageToDisplay(__('Sessions cannot be revoked while the database is in read-only mode.'));
            throw $exception;
        }

        $it = $DB->request([
            'SELECT' => ['users_id', 'session_file'],
            'FROM' => 'glpi_users_sessions',
            'WHERE' => ['login_session_uid' => $login_session_uid],
            'LIMIT' => 1,
        ]);
        $session = $it->current();
        $users_id = $session['users_id'] ?? null;

        // Database cannot be updated when connected to a read-only replica.
        if (!$DB->isReplica()) {
            $DB->delete('glpi_users_sessions', ['login_session_uid' => $login_session_uid]);
            if ($CFG_GLPI['login_history_retention_days'] <= 0) {
                $DB->delete('glpi_users_sessionhistories', ['login_session_uid' => $login_session_uid]);
            } else {
                $DB->update('glpi_users_sessionhistories', [
                    'logged_out_at' => Session::getCurrentTime(),
                    'logout_reason' => $reason,
                    'users_id_revoked_by' => $_SESSION['glpiID'] ?? null,
                ], [
                    'login_session_uid' => $login_session_uid,
                    'logged_out_at' => null,
                ]);
            }
            if ($reason !== self::REVOKE_REASON_EXPIRED && $users_id) {
                $DB->delete('glpi_usertokens', [
                    'users_id' => $users_id,
                    'token_uid' => $login_session_uid,
                ]);
            }
        }

        if (ini_get('session.save_handler') === 'files' && $session) {
            $session_file_path = session_save_path() . DIRECTORY_SEPARATOR . $session['session_file'];
            if (file_exists($session_file_path)) {
                @unlink($session_file_path);
            }
        } elseif (ini_get('session.save_handler') === 'redis' && $session) {
            try {
                self::deleteRedisSession(ini_get('session.save_path'), $session['session_file']);
            } catch (Throwable $e) {
                ErrorHandler::logCaughtException($e);
            }
        }

        if ($reason === self::REVOKE_REASON_ADMIN && $users_id) {
            Log::history($users_id, User::class, [0, '', 'Session revoked'], User::class, Log::HISTORY_LOG_SIMPLE_MESSAGE);
        }
    }

    /**
     * Delete a session stored by the phpredis session handler.
     *
     * Connections are kept for the duration of the process, so that revoking many sessions
     * (e.g. {@link self::revokeSessionsByAge()}) does not open a new connection for each of them.
     *
     * @param string $save_path    The `session.save_path` of the phpredis session handler.
     * @param string $session_file The session file name, as stored in `glpi_users_sessions` (`sess_<session id>`).
     *
     * @throws \RedisException
     */
    private static function deleteRedisSession(string $save_path, string $session_file): void
    {
        $session_id = str_replace('sess_', '', $session_file);
        $settings = self::getRedisSessionConnectionSettings($save_path, $session_id);
        $session_key = $settings['prefix'] . $session_id;

        $connection_key = serialize(array_diff_key($settings, ['prefix' => true]));
        if (isset(self::$redis_connections[$connection_key])) {
            try {
                self::$redis_connections[$connection_key]->del($session_key);
                return;
            } catch (\RedisException) {
                // The connection may have been closed by the server, open a new one.
                unset(self::$redis_connections[$connection_key]);
            }
        }

        $redis = new \Redis();
        $redis->connect(
            $settings['host'],
            $settings['port'],
            $settings['timeout'],
            null,
            $settings['retry_interval'],
            $settings['read_timeout'],
            $settings['context']
        );
        if ($settings['auth'] !== null && !$redis->auth($settings['auth'])) {
            throw new \RedisException('Redis authentication failed.');
        }
        if ($settings['database'] > 0 && !$redis->select($settings['database'])) {
            throw new \RedisException(sprintf('Unable to select the Redis database %d.', $settings['database']));
        }
        $redis->del($session_key);

        self::$redis_connections[$connection_key] = $redis;
    }

    /**
     * Get the connection settings of the server used by the phpredis session handler to store the given session.
     *
     * The save path is a list of servers separated by commas or spaces (e.g. `tcp://host:6379?auth=secret&database=1`
     * or `unix:///path/to/redis.sock?prefix=GLPI_`). When several servers are defined, the server is picked
     * the same way as phpredis does, from a weighted hash of the session ID.
     *
     * @return array{host: string, port: int, timeout: float, read_timeout: float, retry_interval: int, auth: string|list<string>|null, database: int, prefix: string, context: array{stream: array<mixed>}|null}
     *
     * @throws RuntimeException
     */
    private static function getRedisSessionConnectionSettings(string $save_path, string $session_id): array
    {
        $servers = array_map(
            self::parseRedisSessionServer(...),
            preg_split('/[\s,]+/', $save_path, -1, PREG_SPLIT_NO_EMPTY)
        );

        // phpredis prepends each server to its pool, so the pool is browsed from the last server.
        $servers = array_reverse($servers);
        $total_weight = array_sum(array_column($servers, 'weight'));
        if ($total_weight <= 0) {
            throw new RuntimeException('No Redis server defined in the session save path.');
        }

        // phpredis uses the first 4 bytes of the session ID as a native int.
        /** @var array{1: int} $seed */
        $seed = unpack('l', str_pad(substr($session_id, 0, 4), 4, "\0"));
        $position = $seed[1] % $total_weight;

        $offset = 0;
        foreach ($servers as $server) {
            if ($position >= $offset && $position < $offset + $server['weight']) {
                unset($server['weight']);
                return $server;
            }
            $offset += $server['weight'];
        }

        throw new RuntimeException(sprintf('Unable to find the Redis server of the session "%s".', $session_id));
    }

    /**
     * Parse a server definition of the phpredis session handler `session.save_path`.
     *
     * @return array{host: string, port: int, timeout: float, read_timeout: float, retry_interval: int, auth: string|list<string>|null, database: int, prefix: string, context: array{stream: array<mixed>}|null, weight: int}
     */
    private static function parseRedisSessionServer(string $server): array
    {
        [$address, $query] = array_pad(explode('?', $server, 2), 2, '');

        $params = [];
        parse_str($query, $params);

        if (str_starts_with($address, 'unix://')) {
            // `parse_url()` cannot parse unix socket paths, and phpredis ignores the port for them.
            $host = substr($address, strlen('unix://'));
            $port = 0;
        } else {
            if (!str_contains($address, '://')) {
                $address = 'tcp://' . $address;
            }
            /** @phpstan-var array{scheme: string, host: string, port?: int} $url */
            $url = parse_url($address);
            $scheme = strtolower($url['scheme']);
            // phpredis expects the TLS scheme to be kept in the host.
            $host = in_array($scheme, ['tls', 'ssl'], true) ? $scheme . '://' . $url['host'] : $url['host'];
            $port = $url['port'] ?? 6379;
        }

        $auth = $params['auth'] ?? null;
        if (is_array($auth)) {
            // ACL authentication: `auth[]=user&auth[]=password`.
            $auth = array_values(array_map('strval', $auth));
        } elseif (!is_string($auth) || $auth === '') {
            $auth = null;
        }

        return [
            'host'           => $host,
            'port'           => $port,
            'timeout'        => is_numeric($params['timeout'] ?? null) ? (float) $params['timeout'] : 0.0,
            'read_timeout'   => is_numeric($params['read_timeout'] ?? null) ? (float) $params['read_timeout'] : 0.0,
            'retry_interval' => is_numeric($params['retry_interval'] ?? null) ? (int) $params['retry_interval'] : 0,
            'auth'           => $auth,
            'database'       => is_numeric($params['database'] ?? null) ? (int) $params['database'] : 0,
            'prefix'         => is_string($params['prefix'] ?? null) ? $params['prefix'] : 'PHPREDIS_SESSION:',
            // SSL context options, e.g. `stream[verify_peer]=0&stream[cafile]=/path/to/ca.pem`.
            'context'        => is_array($params['stream'] ?? null) ? ['stream' => $params['stream']] : null,
            'weight'         => is_numeric($params['weight'] ?? null) && (int) $params['weight'] > 0 ? (int) $params['weight'] : 1,
        ];
    }

    /**
     * Revokes all sessions for a given user ID except the current one. If no user ID is provided, all sessions except the current one will be revoked.
     * @param int $users_id The user ID or 0 for all users
     * @return void
     * @throws AccessDeniedHttpException
     */
    public static function revokeAllSessionsExceptCurrent(int $users_id = 0): void
    {
        global $DB;

        $is_own_sessions = $users_id > 0 && $users_id === Session::getLoginUserID();
        if (!$is_own_sessions && !Session::haveRight(\Config::$rightname, UPDATE)) {
            throw new AccessDeniedHttpException();
        }

        $current_login_session_uid = Session::getLoginSessionUID();
        $where = [
            'NOT' => ['login_session_uid' => $current_login_session_uid],
        ];
        if ($users_id > 0) {
            $where['users_id'] = $users_id;
        }

        $it_active_sessions = $DB->request([
            'SELECT' => ['users_id', 'login_session_uid'],
            'FROM' => 'glpi_users_sessions',
            'WHERE' => $where,
        ]);

        foreach ($it_active_sessions as $session) {
            self::revokeSession($session['login_session_uid'], self::REVOKE_REASON_ADMIN);
        }
    }

    /**
     * Revokes all the "remember me" tokens of a user, whether or not they match a tracked session.
     */
    public static function revokeRememberMeTokens(int $users_id): void
    {
        global $DB;

        $DB->delete('glpi_usertokens', [
            'type'     => 'rememberme',
            'users_id' => $users_id,
        ]);
    }

    /**
     * Revokes sessions that have been inactive for longer than the specified age.
     * @param int $max_age_seconds The maximum age of sessions in seconds.
     * @return void
     */
    public static function revokeSessionsByAge(int $max_age_seconds): void
    {
        global $DB;

        $threshold_time = date('Y-m-d H:i:s', time() - $max_age_seconds);
        $it = $DB->request([
            'SELECT' => ['login_session_uid'],
            'FROM' => 'glpi_users_sessions',
            'WHERE' => [
                'last_activity_at' => ['<', $threshold_time],
            ],
        ]);

        foreach ($it as $session) {
            self::revokeSession($session['login_session_uid'], self::REVOKE_REASON_EXPIRED);
        }
    }

    /**
     * @param string $filter
     * @return array<string, mixed>
     */
    private function getIPAddressHavingCriteria(string $filter): array
    {
        global $DB;

        try {
            $ips = array_map('trim', explode(',', $filter));
            $ip_criteria = [];
            foreach ($ips as $ip) {
                $is_cidr = str_contains($ip, '/');
                if ($is_cidr) {
                    [$start_ip, $end_ip] = IPUtilities::cidrToRange($ip);
                    $ip_criteria[] = [
                        'RAW' => [
                            (string) QueryFunction::inet6Aton(new QueryIdentifier('ip_address')) => [
                                'BETWEEN',
                                new QueryExpression(
                                    QueryFunction::inet6Aton(new QueryExpression($DB::quoteValue($start_ip)))
                                    . ' AND '
                                    . QueryFunction::inet6Aton(new QueryExpression($DB::quoteValue($end_ip)))
                                ),
                            ],
                        ],
                    ];
                } else {
                    $ip_criteria[] = ['ip_address' => $ip];
                }
            }
        } catch (NetworkException) {
            Session::addMessageAfterRedirect(__s('Invalid IP address filter'), true, ERROR);
            return [];
        }
        return ['OR' => $ip_criteria];
    }

    /**
     * @param int $users_id
     * @param SessionFilterCriteria $filters
     * @return array<string, mixed>
     */
    private function getPHPSessionsCriteria(int $users_id = 0, array $filters = []): array
    {
        global $DB;

        $where = [];
        $having = [];
        $joins = [
            'glpi_users_sessions' => [
                'ON' => [
                    'glpi_users_sessions' => 'login_session_uid',
                    'glpi_users_sessionhistories' => 'login_session_uid', [
                        'AND' => [
                            'glpi_users_sessionhistories.logged_out_at' => null,
                        ],
                    ],
                ],
            ],
        ];

        if ($users_id > 0) {
            $where['glpi_users_sessionhistories.users_id'] = $users_id;
        }

        if (isset($filters['type']) && $filters['type'] === 'api') {
            $where['glpi_users_sessionhistories.auth_type'] = Auth::API;
        }

        if (isset($filters['authtype']) && $filters['authtype'] !== 'all') {
            $where['glpi_users_sessionhistories.auth_type'] = $filters['authtype'];
        }

        if (isset($filters['user']) && $filters['user'] !== '') {
            $joins['glpi_users'] = [
                'ON' => [
                    'glpi_users' => 'id',
                    'glpi_users_sessionhistories' => 'users_id',
                ],
            ];
            $user_filter = '%' . $filters['user'] . '%';
            if ($_SESSION["glpinames_format"] === User::FIRSTNAME_BEFORE) {
                $name1 = 'firstname';
                $name2 = 'realname';
            } else {
                $name1 = 'realname';
                $name2 = 'firstname';
            }

            $where[] = [
                'OR' => [
                    'glpi_users.name' => ['LIKE', $user_filter],
                    'glpi_users.realname' => ['LIKE', $user_filter],
                    'glpi_users.firstname' => ['LIKE', $user_filter],
                    'RAW' => [
                        (string) QueryFunction::concat([
                            new QueryExpression($DB::quoteName("glpi_users.$name1")),
                            new QueryExpression($DB::quoteValue(' ')),
                            new QueryExpression($DB::quoteName("glpi_users.$name2")),
                        ]) => ['LIKE', $user_filter],
                    ],
                ],
            ];
        }

        if (isset($filters['status']) && $filters['status'] === 'active') {
            $where['glpi_users_sessionhistories.logged_out_at'] = null;
        }

        if (isset($filters['ip']) && $filters['ip'] !== '') {
            $ip_having = $this->getIPAddressHavingCriteria($filters['ip']);
            if ($ip_having !== []) {
                $having[] = $ip_having;
            }
        }

        if (!empty($filters['date'] ?? [])) {
            [$start_date, $end_date] = $filters['date'];
            // restrict results to ones where the logged_in_at, last_activity_at or logged_out_at is between these two dates.
            $where[] = [
                'OR' => [
                    [
                        ['glpi_users_sessionhistories.logged_in_at' => ['>=', $start_date]],
                        ['glpi_users_sessionhistories.logged_in_at' => ['<=', $end_date]],
                    ],
                    [
                        ['glpi_users_sessionhistories.logged_out_at' => ['>=', $start_date]],
                        ['glpi_users_sessionhistories.logged_out_at' => ['<=', $end_date]],
                    ],
                    [
                        ['glpi_users_sessions.last_activity_at' => ['>=', $start_date]],
                        ['glpi_users_sessions.last_activity_at' => ['<=', $end_date]],
                    ],
                ],
            ];
        }

        $criteria = [
            'SELECT' => [
                new QueryExpression($DB::quoteValue('web'), '_type'),
                'glpi_users_sessionhistories.id',
                new QueryExpression('glpi_users_sessionhistories.users_id', 'user_identifier'),
                'glpi_users_sessionhistories.login_session_uid',
                QueryFunction::ifnull(new QueryIdentifier('glpi_users_sessions.ip_address'), new QueryIdentifier('glpi_users_sessionhistories.ip_address'), 'ip_address'),
                QueryFunction::ifnull(new QueryIdentifier('glpi_users_sessions.user_agent'), new QueryIdentifier('glpi_users_sessionhistories.user_agent'), 'user_agent'),
                'glpi_users_sessionhistories.auth_type',
                QueryFunction::ifnull(new QueryIdentifier('glpi_users_sessions.created_at'), new QueryIdentifier('glpi_users_sessionhistories.logged_in_at'), 'logged_in_at'),
                'glpi_users_sessions.last_activity_at',
                'glpi_users_sessionhistories.logged_out_at',
                'glpi_users_sessionhistories.logout_reason',
                'glpi_users_sessionhistories.users_id_revoked_by',
                new QueryExpression('NULL', 'date_expiration'),
                new QueryExpression('NULL', 'scopes'),
                new QueryExpression('NULL', 'client'),
                new QueryExpression('NULL', 'client_name'),
            ],
            'FROM' => 'glpi_users_sessionhistories',
            "LEFT JOIN" => $joins,
            'WHERE' => $where,
        ];
        if ($having !== []) {
            $criteria['HAVING'] = $having;
        }
        return $criteria;
    }

    /**
     * @param int $users_id
     * @param SessionFilterCriteria $filters
     * @return array<string, mixed>
     */
    private function getOAuthSessionsCriteria(int $users_id = 0, array $filters = []): array
    {
        global $DB;

        $access_token_lifetime = Server::GLPI_OAUTH_ACCESS_TOKEN_EXPIRES; // Ex: PT1H
        $access_token_lifetime_seconds = (new DateInterval($access_token_lifetime))->s
            + (new DateInterval($access_token_lifetime))->i * 60
            + (new DateInterval($access_token_lifetime))->h * 3600
            + (new DateInterval($access_token_lifetime))->d * 86400;

        $criteria = [
            'SELECT' => [
                new QueryExpression($DB::quoteValue('api'), '_type'),
                new QueryExpression('glpi_oauth_access_tokens.uuid', 'id'),
                'glpi_oauth_access_tokens.user_identifier',
                new QueryExpression('NULL', 'login_session_uid'),
                'glpi_oauth_access_tokens.ip_address',
                'glpi_oauth_access_tokens.user_agent',
                new QueryExpression('NULL', 'auth_type'),
                QueryFunction::dateSub(
                    date: new QueryIdentifier('glpi_oauth_access_tokens.date_expiration'),
                    interval: $access_token_lifetime_seconds,
                    interval_unit: 'SECOND',
                    alias: 'logged_in_at',
                ),
                new QueryExpression('NULL', 'last_activity_at'),
                new QueryExpression('NULL', 'logged_out_at'),
                new QueryExpression('NULL', 'logout_reason'),
                new QueryExpression('NULL', 'users_id_revoked_by'),
                'glpi_oauth_access_tokens.date_expiration',
                'glpi_oauth_access_tokens.scopes',
                'glpi_oauth_access_tokens.client',
                'glpi_oauthclients.name AS client_name',
            ],
            'FROM' => 'glpi_oauth_access_tokens',
            'LEFT JOIN' => [
                'glpi_oauthclients' => [
                    'ON' => [
                        'glpi_oauthclients' => 'identifier',
                        'glpi_oauth_access_tokens' => 'client',
                    ],
                ],
            ],
            'WHERE' => [],
            'HAVING' => [],
        ];

        if (!in_array($filters['type'] ?? 'all', ['all', 'api'], true)) {
            $criteria['WHERE'][] = new QueryExpression('false');
        }
        if (($filters['authtype'] ?? 'all') !== 'all') {
            $criteria['WHERE'][] = new QueryExpression('false');
        }

        if ($users_id > 0) {
            $criteria['WHERE']['user_identifier'] = $users_id;
        }

        if (isset($filters['user']) && $filters['user'] !== '') {
            $criteria['LEFT JOIN']['glpi_users'] = [
                'ON' => [
                    'glpi_users' => 'id',
                    'glpi_oauth_access_tokens' => 'user_identifier',
                ],
            ];
            $user_filter = '%' . $filters['user'] . '%';
            if ($_SESSION["glpinames_format"] === User::FIRSTNAME_BEFORE) {
                $name1 = 'firstname';
                $name2 = 'realname';
            } else {
                $name1 = 'realname';
                $name2 = 'firstname';
            }

            $criteria['WHERE'][] = [
                'AND' => [
                    'NOT' => ['glpi_oauth_access_tokens.user_identifier' => new QueryExpression($DB::quoteName('glpi_oauth_access_tokens.client'))],
                    'OR' => [
                        'glpi_users.name' => ['LIKE', $user_filter],
                        'glpi_users.realname' => ['LIKE', $user_filter],
                        'glpi_users.firstname' => ['LIKE', $user_filter],
                        'RAW' => [
                            (string) QueryFunction::concat([
                                new QueryExpression($DB::quoteName("glpi_users.$name1")),
                                new QueryExpression($DB::quoteValue(' ')),
                                new QueryExpression($DB::quoteName("glpi_users.$name2")),
                            ]) => ['LIKE', $user_filter],
                        ],
                    ],
                ],
            ];
        }

        if (isset($filters['ip']) && $filters['ip'] !== '') {
            $ip_having = $this->getIPAddressHavingCriteria($filters['ip']);
            if ($ip_having !== []) {
                $criteria['HAVING'][] = $ip_having;
            }
        }

        if (!empty($filters['date'] ?? [])) {
            [$start_date, $end_date] = $filters['date'];
            // restrict results to ones where the logged_in_at or date_expiration is between these two dates.
            $criteria['HAVING'][] = [
                'OR' => [
                    [
                        ['logged_in_at' => ['>=', $start_date]],
                        ['logged_in_at' =>  ['<=', $end_date]],
                    ],
                    [
                        ['date_expiration' => ['>=', $start_date]],
                        ['date_expiration' => ['<=', $end_date]],
                    ],
                ],
            ];
        }

        if ($criteria['HAVING'] === []) {
            unset($criteria['HAVING']);
        }

        return $criteria;
    }

    /**
     * @param int $users_id The user ID to filter sessions by. If 0, sessions for all users will be returned.
     * @param SessionFilterCriteria $filters
     * @param int $start The offset for pagination
     * @return list<array<string, mixed>>
     */
    public function getSessions(int $users_id = 0, array $filters = [], int $start = 0): array
    {
        global $DB;

        Profiler::getInstance()->start('SessionTracker::getSessions');

        $query = new QueryUnion([
            $this->getPHPSessionsCriteria($users_id, $filters),
            $this->getOAuthSessionsCriteria($users_id, $filters),
        ]);
        $it = $DB->request([
            'SELECT' => '*',
            'FROM' => $query,
            'ORDER' => [
                new QueryExpression('CASE WHEN ' . $DB::quoteName('logged_out_at') . ' IS NULL THEN 0 ELSE 1 END'),
                'logged_in_at DESC',
            ],
            'START' => $start,
            'LIMIT' => $_SESSION['glpilist_limit'],
        ]);

        $sessions = [];

        Profiler::getInstance()->start('SessionTracker::getSessions - Create DeviceDetector instance');
        $dd = new DeviceDetector();
        $dd->skipBotDetection();
        Profiler::getInstance()->stop('SessionTracker::getSessions - Create DeviceDetector instance');

        $user_cache = [];

        Profiler::getInstance()->start('SessionTracker::getSessions - Loop sessions');
        foreach ($it as $data) {
            $is_current_session = $data['_type'] === 'web' && $data['login_session_uid'] === Session::getLoginSessionUID();

            // Tokens from the client credentials grant have no user identifier
            $is_real_user = is_numeric($data['user_identifier']) && $data['user_identifier'] !== $data['client'];
            if ($is_real_user) {
                $users_id = (int) $data['user_identifier'];
                $user_cache[$users_id] ??= getUserLink($users_id);
            }
            /** @phpstan-ignore-next-line */
            $user = $is_real_user ? $user_cache[$data['user_identifier']] : ('<span class="text-muted">' . __s('Client credentials') . '</span>');

            $session = [
                'id' => $data['id'],
                'type_raw' => $data['_type'],
                'current_session' => $is_current_session,
                'users_id' => $data['user_identifier'],
                'user' => $user,
                'ip_address' => $data['ip_address'],
                'login' => $data['logged_in_at'],
                'last_activity' => $data['last_activity_at'] ?? $data['logged_out_at'],
                'logout_reason' => $data['logout_reason'],
                'users_id_revoked_by' => $data['users_id_revoked_by'],
                'details' => '',
            ];

            if ($data['_type'] === 'api' || $data['auth_type'] === Auth::API) {
                $session['type'] = '<span class="d-flex gap-1"><i class="ti ti-api" aria-hidden="true"></i>' . __s('API') . '</span>';
            } else {
                $session['type'] = '<span class="d-flex gap-1"><i class="ti ti-world" aria-hidden="true"></i>' . __s('Browser') . '</span>';
            }

            $agent_details = $this->getUserAgentDetails($dd, (string) $data['user_agent']);
            if ($data['_type'] === 'api') {
                $session['internal_identifier'] = $data['id'];
                $session['details'] = '<span class="fw-bold">' . htmlescape($data['client_name']) . '</span>&nbsp;&middot;&nbsp;';
                $session['details'] .= '<span class="text-muted">' . htmlescape(implode(', ', json_decode($data['scopes'], true))) . '</span>';
                if ($agent_details !== '') {
                    $session['details'] .= '<br><span>' . $agent_details . '</span>';
                }
            } else {
                $session['internal_identifier'] = $data['login_session_uid'];
                if ($agent_details !== '' && $is_current_session) {
                    $agent_details .= ' <span class="badge badge-outline bg-transparent text-info">' . __s('Current session') . '</span>';
                }
                $session['details'] = '<span>' . $agent_details . '</span>';
            }

            if ($data['_type'] === 'web' && $data['logout_reason']) {
                $reason_label = match ($data['logout_reason']) {
                    self::REVOKE_REASON_USER => _x('logout_reason', 'User logout'),
                    self::REVOKE_REASON_ADMIN => _x('logout_reason', 'Admin revoked'),
                    self::REVOKE_REASON_EXPIRED => _x('logout_reason', 'Session expired'),
                    default => $data['logout_reason'],
                };
                $reason_class = match ($data['logout_reason']) {
                    self::REVOKE_REASON_USER => 'badge badge-outline bg-transparent text-success',
                    self::REVOKE_REASON_ADMIN => 'badge badge-outline bg-transparent text-danger',
                    default => 'badge badge-outline bg-transparent text-info',
                };
                $session['status'] = '<span class="' . htmlescape($reason_class) . '">' . htmlescape($reason_label) . '</span>';
            } else {
                $session['status'] = '<span class="badge badge-outline bg-transparent text-success">' . __s('Active') . '</span>';
                if ($data['_type'] === 'api') {
                    $session['status'] .= '<br><span class="text-muted fs-5">' . htmlescape(sprintf(__('Expires at %s'), $data['date_expiration'])) . '</span>';
                }
            }

            $session['actions'] = '';
            if ($data['_type'] === 'web' && !$data['logged_out_at'] && !$is_current_session) {
                $session['actions'] .= '<button class="btn btn-outline-danger btn-sm gap-1 revoke-session" data-type="web" data-identifier="' . htmlescape($data['login_session_uid']) . '">';
                $session['actions'] .= '<i class="ti ti-logout" aria-hidden="true"></i>' . __s('Revoke') . '</button>';
            } elseif ($data['_type'] === 'api') {
                $session['actions'] .= '<button class="btn btn-outline-danger btn-sm gap-1 revoke-session" data-type="api" data-identifier="' . htmlescape($data['id']) . '">';
                $session['actions'] .= '<i class="ti ti-logout" aria-hidden="true"></i>' . __s('Revoke') . '</button>';
            }

            $sessions[] = $session;
        }

        Profiler::getInstance()->stop('SessionTracker::getSessions - Loop sessions');
        Profiler::getInstance()->stop('SessionTracker::getSessions');
        return $sessions;
    }

    /**
     * Get the HTML description of a user agent, including the browser icon if applicable.
     * @param DeviceDetector $dd
     * @param string $user_agent
     * @return string The description, or an empty string if the user agent could not be parsed
     */
    private function getUserAgentDetails(DeviceDetector $dd, string $user_agent): string
    {
        if ($user_agent === '') {
            return '';
        }

        $dd->setUserAgent($user_agent);
        $dd->parse();

        $client = $dd->getClient();
        $os = $dd->getOs();
        if (!is_array($client) || !is_array($os)) {
            return '';
        }

        $agent_icon = 'ti ti-help';
        if ($client['type'] === 'browser') {
            $agent_icon = self::AGENT_BROWSER_ICONS[strtolower($client['name'])] ?? $agent_icon;
            $agent_description = $client['name'] . ' ' . $client['version'] . ' - ' . $os['name'] . ' ' . $os['version'];
        } else {
            $agent_description = $client['name'] . ' ' . $client['version'];
        }

        return '<i class="' . htmlescape($agent_icon) . ' me-1" aria-hidden="true"></i>' . htmlescape($agent_description);
    }

    /**
     * @param int $users_id
     * @param SessionFilterCriteria $filters
     * @return int
     */
    private function getSessionsCount(int $users_id = 0, array $filters = []): int
    {
        global $DB;

        $type = $filters['type'] ?? 'all';
        $criteria_php = $this->getPHPSessionsCriteria($users_id, $filters);
        $criteria_oauth = ($type === 'api' || $type === 'all') ? $this->getOAuthSessionsCriteria($users_id, $filters) : [];
        // Remove pagination and ordering for count query
        unset($criteria_php['ORDER'], $criteria_php['LIMIT'], $criteria_php['START'],$criteria_oauth['ORDER'], $criteria_oauth['LIMIT'], $criteria_oauth['START']);
        return $DB->request($criteria_php)->count() + ($criteria_oauth ? $DB->request($criteria_oauth)->count() : 0);
    }

    /**
     * Shows the session list
     * @param int $users_id
     * @return void
     */
    public function showSessionList(int $users_id = 0): void
    {
        $users_id = (int) ($_GET['users_id'] ?? $users_id);
        $filters = [
            'user' => $_GET['user'] ?? '',
            'status' => $_GET['status'] ?? 'active',
            'type' => $_GET['type'] ?? 'all',
            'authtype' => $_GET['authtype'] ?? 'all',
            'ip' => $_GET['ip'] ?? '',
            'date' => $_GET['date'] ?? '',
        ];
        $start = (int) ($_GET['start'] ?? 0);
        try {
            $filters['date'] = json_decode($filters['date'], true);
            if (!empty($filters['date']) && (count($filters['date']) === 1 || $filters['date'][0] === $filters['date'][1])) {
                // Same date selected. cover the full days as may be expected
                $new_start_date = date('Y-m-d 00:00:00', strtotime($filters['date'][0]));
                $new_end_date = date('Y-m-d 23:59:59', strtotime($filters['date'][0]));
                $filters['date'] = [$new_start_date, $new_end_date];
            }
        } catch (JsonException) {
            $filters['date'] = '';
        }

        if ($users_id !== Session::getLoginUserID() && !Session::haveRight(\Config::$rightname, UPDATE)) {
            throw new AccessDeniedHttpException();
        }
        if ($users_id > 0) {
            unset($filters['user']);
        }

        TemplateRenderer::getInstance()->display('pages/setup/sessiontracker/sessiontracker.html.twig', [
            'sessions' => $this->getSessions($users_id, $filters, $start),
            'sessions_count' => $this->getSessionsCount($users_id, $filters),
            'filters' => $filters,
            'start' => $start,
            'href' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
            'is_admin_view' => $users_id === 0,
        ]);
    }
}
