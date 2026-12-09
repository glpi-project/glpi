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

declare(strict_types=1);

namespace Glpi\Security\ReAuth;

use Glpi\Application\Environment;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\RedirectException;
use Glpi\Kernel\Kernel;
use Glpi\Toolbox\SingletonTrait;
use InvalidArgumentException;
use RuntimeException;
use Safe\DateTime;
use Symfony\Component\HttpFoundation\Request;

use function Safe\parse_url;

final class ReAuthManager
{
    use SingletonTrait;
    public const int REAUTH_DELAY_SECONDS = 15 * MINUTE_TIMESTAMP;

    /**
     * Query parameter added to GET replays, asking for the origin page to be restored from the
     * session on the replayed request. Acted upon by the ReAuthReplayListener.
     */
    public const string RESTORE_REFERER_PARAM = '_glpi_reauth_restore_referer';

    private ?ReAuthStrategyInterface $strategy = null;

    /**
     * @var ReAuthStrategyInterface[]
     */
    private array $additional_strategies = [];

    /**
     * @throws RedirectException|AccessDeniedHttpException
     */
    public function checkReAuthenticationOrRedirect(): void
    {
        if ($this->isReAuthenticated()) {
            return;
        }

        $this->redirectToReauth();
    }

    /**
     * Redirect to reauth prompt and save current request data (url + post data)
     *
     * Requests that cannot display the prompt (AJAX, or a client expecting anything else than
     * HTML) are denied instead of being redirected.
     *
     * @throws RedirectException|AccessDeniedHttpException
     */
    public function redirectToReauth(): never
    {
        global $CFG_GLPI;

        if (!$this->canDisplayPrompt()) {
            throw new AccessDeniedHttpException('Re-authentication required.');
        }

        $this->setRequestedTarget();

        $referer = \Html::getRefererUrl();
        // Set Origin URL except if it's a path to the reauth controller, to prevent looping.
        $this->setOriginURL(
            ($referer !== null && !$this->isReAuthRoute($referer)) ? $referer : $CFG_GLPI["root_doc"]
        );

        throw new RedirectException($CFG_GLPI['root_doc'] . '/ReAuth/Prompt');
    }

    /**
     * User has a valid reauth session
     */
    public function isReAuthenticated(): bool
    {
        // bypass reauth - this constant will be removed in a next glpi 12.x release
        // do not rely on it
        if (GLPI_DISABLE_REAUTH === true) {
            return true;
        }

        $current_limit_timestamp = $_SESSION['glpi_reauth_until'] ?? null;
        $calculated_limit_timestamp = (new DateTime(\Session::getCurrentTime()))->getTimestamp();

        return $current_limit_timestamp !== null && $current_limit_timestamp > $calculated_limit_timestamp;
    }

    /**
     * Delegate the prompt form submission to the selected strategy.
     *
     * The whole request is forwarded: extracting the relevant fields is the strategy's
     * responsibility, as their number and meaning depend on the verification method.
     */
    public function verify(Request $request): bool
    {
        $strategy = $this->getStrategy();

        return $strategy->verify(\Session::getLoginUserID(), $request);
    }

    /**
     * Mark the current user as reauthenticated.
     *
     * Set the reauth session validity to now + delay (self::REAUTH_DELAY_SECONDS).
     * To be called once the strategy verification succeeded.
     */
    public function authenticate(): void
    {
        $_SESSION['glpi_reauth_until'] = (new DateTime(\Session::getCurrentTime()))
            ->modify('+' . self::REAUTH_DELAY_SECONDS . ' seconds')
            ->getTimestamp();
    }

    /**
     * Drop the current reauth session validity.
     *
     * After this call, the user is no longer considered reauthenticated and any
     * action requiring reauth will redirect to the prompt again.
     *
     * This is only meant to set up the "not reauthenticated" state in e2e tests
     * (Cypress/Playwright), so it is restricted to test environments and throws
     * anywhere else.
     */
    public function revoke(): void
    {
        $environment = Environment::get();
        if ($environment !== Environment::TESTING && $environment !== Environment::E2E) {
            throw new RuntimeException(
                'ReAuthManager::revoke() must not be called outside of the "testing" and "e2e_testing" environments.'
            );
        }

        unset($_SESSION['glpi_reauth_until']);
    }

    public function getLabel(): string
    {
        return $this->getStrategy()->getLabel();
    }

    public function getPromptTemplate(): string
    {
        return $this->getStrategy()->getPromptTemplate();
    }

    public function getRequestedURL(): string
    {
        return $_SESSION['glpi_reauth_requested_url'] ?? '/';
    }

    /**
     * URL of the page the user was on when the reauth-requiring action was triggered.
     */
    public function getOriginURL(): string
    {
        global $CFG_GLPI;

        return $_SESSION['glpi_reauth_origin_url'] ?? $CFG_GLPI["root_doc"];
    }

    public function setOriginURL(string $url): void
    {
        $_SESSION['glpi_reauth_origin_url'] = $url;
    }

    /**
     * Data to submit along with the replayed request.
     *
     * The replayed request must be able to send the user back to the origin page (the referer
     * captured on the first pass, @see getOriginURL())
     *
     * Only the @see self::RESTORE_REFERER_PARAM parameter is sent, whatever the method: it lands
     * in $_GET or in $_POST depending on it, and the ReAuthReplayListener restores the origin page
     * from the session on either.
     *
     * @return array<string, string>
     */
    public function getReplayData(): array
    {
        $reauth_data = $_SESSION['glpi_reauth_requested_post_data'] ?? [];

        return $reauth_data + [self::RESTORE_REFERER_PARAM => '1'];
    }

    /**
     * @return 'POST'|'GET'
     */
    public function getRequestedMethod(): string
    {
        return $_SESSION['glpi_reauth_requested_httpmethod'] ?? 'GET';
    }

    public function getVerifyUrl(): string
    {
        return $this->getStrategy()->getVerifyUrl();
    }

    public function getVerifyHttpMethod(): string
    {
        return $this->getStrategy()->getVerifyHttpMethod();
    }

    /**
     * returns true if at least one of the item_types require reauth
     *
     * @param array<int, class-string<\CommonGLPI>> $item_types item type to check
     */
    public function atLeastOneItemTypesRequiresReauthentication(array $item_types): bool
    {
        foreach ($item_types as $item_type) {
            if (!is_a($item_type, \CommonGLPI::class, true)) {
                throw new InvalidArgumentException(sprintf('Invalid item type "%s"', (string) $item_type));
            }
        }

        return array_reduce(
            $item_types,
            fn(bool $carry, string $item_type): bool => $carry || $item_type::isUserReauthenticationNeeded(),
            false
        );
    }

    /**
     * Whether the strategy selected for the current user is of the given class.
     *
     * An endpoint dedicated to one strategy must check it: being available for the user is not
     * enough, a higher priority strategy may be the one they have to pass.
     *
     * @param class-string<ReAuthStrategyInterface> $strategy_class
     */
    public function isSelectedStrategy(string $strategy_class): bool
    {
        return $this->getStrategy() instanceof $strategy_class;
    }

    /**
     * Register a new strategy in available strategies
     */
    public function registerStrategy(ReAuthStrategyInterface $strategy): void
    {
        $this->additional_strategies[$strategy::class] = $strategy;
    }

    /**
     * Record the request that was requires reauthentication (url + POST/GET data)
     */
    private function setRequestedTarget(): void
    {
        /** @var Kernel $kernel */
        global $kernel;
        $request = $kernel->getMainRequest();
        $is_post = $request->isMethod('POST');

        // For POST requests, the GET query string in the action URL is preserved by the
        // browser on replay, so it must be stored. For GET requests, the browser rebuilds
        // the query string from the form fields on submit, so keeping it here would be
        // both useless and misleading.
        // Root-relative, as PHP may not see the browser scheme behind a proxy;
        // one leading slash only, so "//host" cannot become a protocol-relative URL.
        $current_url = '/' . ltrim($request->getBaseUrl() . $request->getPathInfo(), '/\\');
        $query_string = $request->getQueryString();
        if ($is_post && $query_string !== null) {
            $current_url .= '?' . $query_string;
        }

        $this->setRequestedURL($current_url);
        $this->setRequestedMethod($is_post ? 'POST' : 'GET');
        $this->setRequestedData($is_post ? $request->request->all() : $request->query->all());
    }

    private function getStrategy(): ReAuthStrategyInterface
    {
        if ($this->strategy === null) {
            $this->strategy = $this->resolvePreferred(\Session::getLoginUserID());
        }

        return $this->strategy;
    }

    private function resolvePreferred(int $users_id): ReAuthStrategyInterface
    {
        $available = $this->getAvailableStrategies($users_id);

        if ($available === []) {
            throw new RuntimeException('No re-authentication strategy available for this user');
        }

        // Sort strategies by priority (descending): highest priority first
        usort($available, static fn($a, $b): int => $b->getPriority() <=> $a->getPriority());

        return $available[0];
    }

    private function isReAuthRoute(string $url): bool
    {
        global $CFG_GLPI;

        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path)) {
            return false;
        }

        return str_starts_with($path, $CFG_GLPI['root_doc'] . '/ReAuth/');
    }

    /**
     * @return ReAuthStrategyInterface[]
     */
    private function getAvailableStrategies(int $users_id): array
    {
        $strategies = [];

        // native strategies
        foreach (ReAuthStrategyEnum::cases() as $case) {
            $strategy = $case->createStrategy();
            if ($strategy->isAvailable($users_id)) {
                $strategies[] = $strategy;
            }
        }

        // add registered strategies (from plugins)
        foreach ($this->additional_strategies as $strategy) {
            if ($strategy->isAvailable($users_id)) {
                $strategies[] = $strategy;
            }
        }

        return $strategies;
    }

    private function setRequestedURL(string $url): void
    {
        $_SESSION['glpi_reauth_requested_url'] = $url;
    }

    /** @param array<string, string> $data */
    private function setRequestedData(array $data): void
    {
        $_SESSION['glpi_reauth_requested_post_data'] = $data;
    }

    /**
     * @param 'POST'|'GET' $http_method
     */
    private function setRequestedMethod(string $http_method): void
    {
        $_SESSION['glpi_reauth_requested_httpmethod'] = match ($http_method) {
            'GET'  => 'GET',
            'POST' => 'POST',
            default => throw new \LogicException(sprintf('Unsupported HTTP method for redirect: %s', $http_method)),
        };
    }

    /**
     * Requests that cannot be answered with the prompt page are denied instead of redirected.
     */
    private function canDisplayPrompt(): bool
    {
        /** @var Kernel $kernel */
        global $kernel;

        $request = $kernel->getMainRequest();

        return !$request->isXmlHttpRequest() && $request->getPreferredFormat() === 'html';
    }
}
