<?php

declare(strict_types=1);

namespace Igniter\Storefront\Tests\Http;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

it('gives every throttled storefront route its own rate limit counter', function(): void {
    $prefixes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn(RoutingRoute $route): bool => str_starts_with((string)$route->getName(), 'igniter.theme.'))
        ->flatMap(fn(RoutingRoute $route) => collect($route->gatherMiddleware())
            ->filter(fn($middleware): bool => is_string($middleware) && str_starts_with($middleware, 'throttle:'))
            ->map(fn(string $middleware): array => explode(',', substr($middleware, 9))))
        ->values();

    expect($prefixes)->not->toBeEmpty()
        ->and($prefixes->every(fn(array $parameters): bool => count($parameters) === 3 && $parameters[2] !== ''))->toBeTrue()
        ->and($prefixes->pluck(2)->duplicates())->toBeEmpty();
});

it('keeps address lookups from using up the coupon rate limit', function(): void {
    $suggestions = Route::getRoutes()->getByName('igniter.theme.fulfillment.suggestions')->gatherMiddleware();
    $coupon = Route::getRoutes()->getByName('igniter.theme.cart.coupon')->gatherMiddleware();

    expect($suggestions)->toContain('throttle:120,1,igniter.storefront.fulfillment.suggestions:')
        ->and($coupon)->toContain('throttle:10,1,igniter.storefront.cart.coupon:');
});

it('makes the fulfilment requests wait for each other on the session', function(): void {
    foreach (['fulfillment', 'fulfillment.locate', 'fulfillment.suggestions', 'fulfillment.place', 'fulfillment.update', 'session'] as $name) {
        expect(Route::getRoutes()->getByName('igniter.theme.'.$name)->locksFor())->toBe(10, $name);
    }
});
