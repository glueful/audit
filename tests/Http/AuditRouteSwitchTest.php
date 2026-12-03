<?php

declare(strict_types=1);

namespace Glueful\Extensions\Audit\Tests\Http;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Audit\AuditServiceProvider;
use Glueful\Routing\Router;
use Glueful\Routing\RouteSwitches;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * The read API sits behind the `audit.routes_enabled` framework route switch: its value is part
 * of the cached route table's signature, so turning it off in `.env` removes the routes instead
 * of leaving them live under the route cache.
 */
final class AuditRouteSwitchTest extends TestCase
{
    private const SWITCH = 'audit.routes_enabled';

    public function testRoutesRegisterByDefault(): void
    {
        [$routes, $context] = $this->load(new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing'));

        self::assertSame(['GET /audit-logs', 'GET /audit-logs/{uuid}'], $routes);
        self::assertSame('1', $context->routeSignatureInputs()[RouteSwitches::SIGNATURE_PREFIX . self::SWITCH] ?? null);
    }

    public function testSwitchingOffRemovesEveryRoute(): void
    {
        $context = new ApplicationContext(basePath: sys_get_temp_dir(), environment: 'testing');
        $context->overrideConfig(self::SWITCH, false);

        [$routes, $context] = $this->load($context);

        self::assertSame([], $routes);
        self::assertSame('0', $context->routeSignatureInputs()[RouteSwitches::SIGNATURE_PREFIX . self::SWITCH] ?? null);
    }

    public function testTheProviderDeclaresTheSwitchWithTheConfigDefault(): void
    {
        $audit = require __DIR__ . '/../../config/audit.php';

        self::assertSame([self::SWITCH => (bool) $audit['routes_enabled']], AuditServiceProvider::ROUTE_SWITCHES);
    }

    /**
     * Runs the provider's register() (config defaults + switch declaration), then loads the
     * routes file into a Router that sees only the switches (no ApplicationContext binding keeps
     * the route cache off).
     *
     * @return array{0: list<string>, 1: ApplicationContext} sorted "METHOD /path" routes
     */
    private function load(ApplicationContext $context): array
    {
        $switches = RouteSwitches::forContext($context);
        (new AuditServiceProvider(self::container([
            ApplicationContext::class => $context,
            RouteSwitches::class => $switches,
        ])))->register($context);

        $router = new Router(self::container([RouteSwitches::class => $switches]));
        (static function (Router $router, string $path): void {
            require $path;
        })($router, dirname(__DIR__, 2) . '/routes/routes.php');

        $routes = array_map(
            static fn (array $route): string => $route['method'] . ' ' . $route['path'],
            $router->getAllRoutes()
        );
        sort($routes);

        return [$routes, $context];
    }

    /** @param array<string, object> $services */
    private static function container(array $services): ContainerInterface
    {
        return new class ($services) implements ContainerInterface {
            /** @param array<string, object> $services */
            public function __construct(private array $services)
            {
            }

            public function get(string $id): mixed
            {
                return $this->services[$id] ?? throw new \RuntimeException("Unknown service: {$id}");
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };
    }
}
