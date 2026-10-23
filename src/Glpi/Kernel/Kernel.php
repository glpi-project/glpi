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

namespace Glpi\Kernel;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Glpi\Application\Environment;
use Glpi\Application\SystemConfigurator;
use Glpi\DependencyInjection\Compiler\RemoveUnwantedTwigExtensionsPass;
use Override;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bundle\DebugBundle\DebugBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Bundle\WebProfilerBundle\WebProfilerBundle;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\UX\TwigComponent\TwigComponentBundle;
use Throwable;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    private LoggerInterface $logger;

    private bool $in_reboot = false;

    private ?Request $main_request = null;

    public function __construct(?string $env = null)
    {
        // Initialize system configuration.
        // It must be done after the autoload inclusion that requires some constants to be defined (e.g. GLPI_VERSION).
        // It must be done before the Kernel boot as some of the define constants must be defined during the boot sequence
        // and as it initializes the error handler that will catch errors that may happen during the boot sequence.
        $configurator = new SystemConfigurator($this->getProjectDir(), $env);
        $this->logger = $configurator->getLogger();

        $env = Environment::get();
        parent::__construct(
            $env->value,
            // `debug: true` will ensure that cache is recompiled everytime a corresponding resource is updated.
            // Reserved for dev/test environments as it consumes many disk I/O.
            debug: $env->shouldExpectResourcesToChange(),
        );
    }

    /**
     * Returns the cache root directory.
     */
    public static function getCacheRootDir(): string
    {
        // FIXME: Inject it as a DI parameter when corresponding services will be instanciated from the DI system.
        $env = Environment::get();
        return GLPI_CACHE_DIR . '/' . $env->getCacheVersion() . '-' . $env->value;
    }

    /**
     * Get the main request object.
     *
     * @FIXME   This method exist to prevent using `Request::createFromGlobals()` too late in the application process.
     *          Indeed, an exception may be thrown when uploaded files have been moved already, since Symfony throws
     *          a `FileNotFoundException` when the `$_FILES` state refers to an unexisting file in the temporary upload
     *          dir.
     *          The goal is to replace all usages of this method by a way to get the request object directly from
     *          the dependency injection system.
     *
     * @return Request
     */
    public function getMainRequest(): Request
    {
        if ($this->main_request !== null) {
            // Web context case.
            //
            // The `main_request` property is set in web context, when the `public/index.php` script
            // call the `Kernel::handle($request)` method.
            return $this->main_request;
        }

        // CLI and test suite contexts.
        //
        // Fallback to a request object created from globals each time, since some tests are mocking super globals.
        return Request::createFromGlobals();
    }

    #[Override()]
    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 3);
    }

    #[Override()]
    public function getCacheDir(): string
    {
        return self::getCacheRootDir() . '/app';
    }

    #[Override()]
    public function getLogDir(): string
    {
        return GLPI_LOG_DIR;
    }

    #[Override()]
    public function registerBundles(): iterable
    {
        $bundles = [];

        $bundles[] = new FrameworkBundle();
        $bundles[] = new TwigBundle();
        $bundles[] = new TwigComponentBundle();
        $bundles[] = new DoctrineBundle();

        if (Environment::get()->shouldEnableExtraDevAndDebugTools()) {
            $dev_bundles_classes = [
                WebProfilerBundle::class,
                DebugBundle::class,
            ];
            foreach ($dev_bundles_classes as $bundle_class) {
                if (\class_exists($bundle_class)) {
                    $bundles[] = new $bundle_class();
                }
            }
        }

        return $bundles;
    }

    #[Override()]
    public function boot(): void
    {
        $already_booted = $this->booted;

        parent::boot();

        $container = $this->container;

        if (!($container instanceof ContainerInterface)) {
            throw new RuntimeException('Services container is expected to be set.');
        }

        $container->set('logger', $this->logger); // Define synthetic logger service

        if (!$already_booted && !$this->in_reboot) {
            $event_dispatcher = $container->get('event_dispatcher');

            if (!($event_dispatcher instanceof EventDispatcherInterface)) {
                throw new RuntimeException('Event dispatcher service is expected to be registered in the services container.');
            }

            $event_dispatcher->dispatch(new PostBootEvent());
        }
    }

    #[Override()]
    public function reboot(?string $warmupDir): void
    {
        $this->in_reboot = true;

        parent::reboot($warmupDir);

        $this->in_reboot = false;
    }

    #[Override()]
    public function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST, bool $catch = true): Response
    {
        if (HttpKernelInterface::MAIN_REQUEST === $type) {
            $this->main_request = $request;
        }

        return parent::handle($request, $type, $catch);
    }

    #[Override()]
    protected function buildContainer(): ContainerBuilder
    {
        // Exit with a clear message if there is a missing write access that would prevent the Symfony container
        // to be built. This prevent to have a useless generic messages and no available logs when both the cache
        // and the log dirs are not writable.
        foreach ([$this->getCacheDir(), $this->getBuildDir(), $this->getLogDir()] as $dir) {
            if (
                (is_dir($dir) === false && @mkdir($dir, recursive: true) === false) // @phpstan-ignore theCodingMachineSafe.function
                || is_writable($dir) === false
            ) {
                $filesystem = new Filesystem();
                $relative_path = $filesystem->makePathRelative($dir, $this->getProjectDir());

                echo sprintf('Unable to write in the `%s` directory.', $relative_path) . PHP_EOL;
                echo 'Files ACL must be fixed.' . PHP_EOL;
                exit(1); // @phpstan-ignore glpi.forbidExit (Script execution should be stopped to prevent further errors)
            }
        }

        return parent::buildContainer();
    }

    #[Override()]
    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        // Must run AFTER Symfony\Bundle\TwigBundle\DependencyInjection\Compiler\ExtensionPass,
        // which is registered at TYPE_BEFORE_OPTIMIZATION with priority 10
        // In Symfony\Bundle\TwigBundle\TwigBundle
        $container->addCompilerPass(
            new RemoveUnwantedTwigExtensionsPass(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            9
        );
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $projectDir = $this->getProjectDir();

        $container->import($projectDir . '/dependency_injection/framework.php', 'php');
        $container->import($projectDir . '/dependency_injection/services.php', 'php');
        $container->import($projectDir . '/dependency_injection/twig.php', 'php');
        $container->import($projectDir . '/dependency_injection/twig_component.php', 'php');
        $container->import($projectDir . '/dependency_injection/doctrine.php', 'php');
        $container->import($projectDir . '/dependency_injection/web_profiler.php', 'php');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        // Global core controllers
        $routes->import($this->getProjectDir() . '/src/Glpi/Controller', 'attribute');

        // Env-specific route files.
        if (\is_file($path = $this->getProjectDir() . '/routes/' . $this->environment . '.php')) {
            (require $path)($routes->withPath($path), $this);
        }
    }

    /**
     * Send the response and catch any exception that may occurs to forward it to the request error handling.
     *
     * It permits to correctly handle errors that may be thrown during the response sending. This will mainly
     * occurs when handling the GLPI legacy scripts using a streamed response, but may also rarely occurs
     * in other contexts.
     *
     * @param Request $request
     * @param Response $response
     */
    public function sendResponse(Request $request, Response $response): void
    {
        try {
            $response->send();
        } catch (Throwable $exception) {
            $dispatcher = $this->container?->get('event_dispatcher');

            if (!($dispatcher instanceof EventDispatcherInterface)) {
                throw new RuntimeException(
                    'Event dispatcher service is expected to be registered in the services container.',
                    $exception->getCode(),
                    $exception
                );
            }

            $event = new ExceptionEvent($this, $request, self::MAIN_REQUEST, $exception);
            $dispatcher->dispatch($event, KernelEvents::EXCEPTION);

            if ($event->hasResponse()) {
                $event->getResponse()->send();
            } else {
                throw $exception;
            }
        }
    }
}
