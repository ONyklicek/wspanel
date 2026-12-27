<?php

namespace Tests\Unit;

use App\Http\Middleware\ConfirmedOnDevice;
use App\Http\Middleware\DeviceMay;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/** The app is written by docs/openapi-app.yaml: every route is there, with what it needs. */
class MobileApiDocsTest extends TestCase
{
    public function test_the_description_matches_the_routes(): void
    {
        $described = [];
        foreach (Yaml::parseFile(base_path('../docs/openapi-app.yaml'))['paths'] as $path => $operations) {
            foreach (array_intersect_key($operations, array_flip(['get', 'post', 'put', 'patch', 'delete'])) as $method => $o) {
                $refs = array_column($o['parameters'] ?? [], '$ref');
                preg_match('/^ability (\w+)/', $o['description'] ?? '', $m);
                $described[strtoupper($method).' '.$path] = [$m[1] ?? 'read', in_array('#/components/parameters/Confirmation', $refs, true)];
            }
        }
        $routes = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/app/v1') && $route->getName() !== 'api.app.pair') {
                $middleware = implode(' ', $route->gatherMiddleware());
                preg_match('/'.preg_quote(DeviceMay::class, '/').':(\w+)/', $middleware, $m);
                $routes[$route->methods()[0].' '.substr($route->uri(), strlen('api/app/v1'))] = [$m[1], str_contains($middleware, ConfirmedOnDevice::class)];
            }
        }
        unset($described['POST /pair']);
        ksort($described);
        ksort($routes);
        $this->assertSame($routes, $described);
    }
}
