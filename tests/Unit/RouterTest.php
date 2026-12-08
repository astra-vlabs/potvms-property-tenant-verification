<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\HttpException;
use App\Core\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    public function testMatchesParametersAndGroupMiddleware(): void
    {
        $router = new Router();
        $router->group(['prefix' => '/tenant', 'middleware' => ['auth', 'role:tenant']], static function (Router $r): void {
            $r->post('/tenancies/{id}/confirm', ['C', 'confirm'], ['throttle:x']);
        });
        $match = $router->match('POST', '/tenant/tenancies/abc-123/confirm');
        $this->assertSame(['C', 'confirm'], $match['handler']);
        $this->assertSame(['id' => 'abc-123'], $match['params']);
        $this->assertSame(['auth', 'role:tenant', 'throttle:x'], $match['middleware']);
    }

    public function testUnknownPathIs404(): void
    {
        try {
            (new Router())->match('GET', '/nope');
            $this->fail('Expected 404');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function testWrongMethodIs405(): void
    {
        $router = new Router();
        $router->get('/x', ['C', 'x']);
        try {
            $router->match('POST', '/x');
            $this->fail('Expected 405');
        } catch (HttpException $e) {
            $this->assertSame(405, $e->status);
        }
    }

    public function testHeadIsServedByGet(): void
    {
        $router = new Router();
        $router->get('/x', ['C', 'x']);
        $this->assertSame(['C', 'x'], $router->match('HEAD', '/x')['handler']);
    }

    public function testParametersDoNotCrossSegments(): void
    {
        $router = new Router();
        $router->get('/files/{id}', ['C', 'x']);
        $this->expectException(HttpException::class);
        $router->match('GET', '/files/a/b');
    }

    public function testDuplicateRoutesAreRejected(): void
    {
        $router = new Router();
        $router->get('/x', ['C', 'x']);
        $this->expectException(\LogicException::class);
        $router->get('/x', ['C', 'y']);
    }

    public function testApplicationRouteTableLoadsWithoutDuplicates(): void
    {
        $router = new Router();
        (require __DIR__ . '/../../config/routes.php')($router);
        $this->assertNotEmpty($router->routes());
        foreach ($router->routes() as $route) {
            $this->assertTrue(class_exists($route['handler'][0]), 'Missing controller ' . $route['handler'][0]);
            $this->assertTrue(method_exists($route['handler'][0], $route['handler'][1]), 'Missing action ' . implode('::', $route['handler']));
        }
    }
}
