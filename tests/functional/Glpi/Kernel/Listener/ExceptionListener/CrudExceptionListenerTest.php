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

namespace tests\units\Glpi\Kernel\Listener\ExceptionListener;

use Glpi\Exception\Crud\AddException;
use Glpi\Exception\Crud\CrudException;
use Glpi\Exception\Crud\UpdateException;
use Glpi\Exception\Crud\ValidationException;
use Glpi\Exception\Http\HttpException;
use Glpi\Http\RedirectResponse;
use Glpi\Kernel\Listener\ExceptionListener\CrudExceptionListener;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

final class CrudExceptionListenerTest extends DbTestCase
{
    public function tearDown(): void
    {
        unset($_SERVER['HTTP_REFERER']);
        parent::tearDown();
    }

    private function dispatch(Throwable $throwable, Request $request, int $request_type = HttpKernelInterface::MAIN_REQUEST): ExceptionEvent
    {
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            $request_type,
            $throwable
        );

        (new CrudExceptionListener())->onKernelException($event);

        return $event;
    }

    public function testTechnicalFailureRedirectsBackWithAMessage(): void
    {
        $this->login();
        $_SERVER['HTTP_REFERER'] = 'http://localhost/front/computer.form.php?id=5';

        $event = $this->dispatch(
            new UpdateException('Cannot update the Computer #5: the database is a read-only replica.', 'The database is <read-only>.'),
            Request::create('/front/computer.form.php', 'POST')
        );

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('http://localhost/front/computer.form.php?id=5', $response->getTargetUrl());

        // The user message is displayed, the technical message is logged
        $this->hasSessionMessages(ERROR, ['The database is &lt;read-only&gt;.']);
        $this->hasPhpLogRecordThatContains(
            'Caught Glpi\Exception\Crud\UpdateException: Cannot update the Computer #5: the database is a read-only replica.',
            LogLevel::ERROR
        );
    }

    public function testBusinessRefusalRedirectsBackWithoutLogging(): void
    {
        $this->login();
        $_SERVER['HTTP_REFERER'] = 'http://localhost/front/computer.form.php?id=5';

        $event = $this->dispatch(
            new ValidationException('The Computer #5 cannot be found.', 'Item not found'),
            Request::create('/front/computer.form.php', 'POST')
        );

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('http://localhost/front/computer.form.php?id=5', $response->getTargetUrl());

        $this->hasSessionMessages(ERROR, ['Item not found']);
        // No log record expected: the test case checks that no unexpected log has been emitted
    }

    public static function nonHtmlRequestProvider(): iterable
    {
        $ajax_request = Request::create('/ajax/something.php', 'POST');
        $ajax_request->headers->set('X-Requested-With', 'XMLHttpRequest');

        $json_request = Request::create('/api/something', 'POST');
        $json_request->headers->set('Accept', 'application/json');

        foreach (['AJAX' => $ajax_request, 'JSON' => $json_request] as $type => $request) {
            yield $type . ' technical failure' => [
                'request'   => $request,
                'exception' => new AddException('Cannot write the new Computer into the database.', 'Saving failed.'),
                'status'    => 500,
                'message'   => 'Saving failed.',
            ];
            yield $type . ' business refusal' => [
                'request'   => $request,
                'exception' => new ValidationException('The Computer #5 cannot be found.', 'Item not found'),
                'status'    => 422,
                'message'   => 'Item not found',
            ];
        }
    }

    #[DataProvider('nonHtmlRequestProvider')]
    public function testNonHtmlRequestIsConvertedToAnHttpError(Request $request, CrudException $exception, int $status, string $message): void
    {
        $this->login();

        $event = $this->dispatch($exception, $request);

        // No response: the error controller renders the HTTP error in the expected format
        $this->assertNull($event->getResponse());

        $http_exception = $event->getThrowable();
        $this->assertInstanceOf(HttpException::class, $http_exception);
        $this->assertSame($status, $http_exception->getStatusCode());
        $this->assertSame($message, $http_exception->getMessageToDisplay());
        $this->assertSame($exception, $http_exception->getPrevious());
    }

    public function testOtherExceptionsAreIgnored(): void
    {
        $exception = new RuntimeException('Not a CRUD exception');
        $event = $this->dispatch($exception, Request::create('/front/computer.form.php', 'POST'));

        $this->assertNull($event->getResponse());
        $this->assertSame($exception, $event->getThrowable());
    }

    public function testSubRequestsAreIgnored(): void
    {
        $exception = new AddException('Cannot write the new Computer into the database.');
        $event = $this->dispatch(
            $exception,
            Request::create('/front/computer.form.php', 'POST'),
            HttpKernelInterface::SUB_REQUEST
        );

        $this->assertNull($event->getResponse());
        $this->assertSame($exception, $event->getThrowable());
    }
}
