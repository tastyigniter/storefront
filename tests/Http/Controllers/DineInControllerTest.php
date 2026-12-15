<?php

declare(strict_types=1);

namespace Igniter\Storefront\Tests\Http\Controllers;

require_once __DIR__.'/../../Fakes/DineIn.php';

use Igniter\Cart\Classes\OrderManager;
use Igniter\Cart\Models\Order;
use Igniter\Local\Facades\Location;
use Igniter\Reservation\Models\DiningArea;
use Igniter\Reservation\Models\DiningTable;
use Igniter\Storefront\Http\RouteRegistrar;
use Igniter\Storefront\Support\DineInTables;
use Igniter\Storefront\Support\StorefrontRoutes;
use IgniterLabs\DineIn\Models\Tab;
use IgniterLabs\DineIn\Support\Courses;
use IgniterLabs\DineIn\Support\Seating;
use IgniterLabs\DineIn\Support\Tabs;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Mockery;

use function Igniter\Storefront\Tests\Fakes\fakeDineInTabsTable;

beforeEach(function(): void {
    $this->location = currentLocation();
    DineInTables::$enabled = true;
    Tab::$tabs = [];
    Tabs::reset();

    // The theme routes were registered at boot, before the extension counted as installed.
    Route::middleware(config('igniter-routes.middleware', []))->name('igniter.theme.')->group(function(Router $router): void {
        (new RouteRegistrar)->register($router);
    });
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function(): void {
    DineInTables::$enabled = false;
    Tab::$tabs = [];
    Tabs::reset();
});

it('registers the dine-in routes when the extension is installed', function(): void {
    expect(Route::has('igniter.theme.dinein.kitchen'))->toBeTrue()
        ->and(Route::getRoutes()->getByName('igniter.theme.dinein.pay')->gatherMiddleware())->toContain('throttle:60,1,igniter.storefront.dinein.pay:');
});

it('remembers the course for a basket line', function(): void {
    $this->from('/order')
        ->post(route('igniter.theme.dinein.course'), ['row_id' => 'abc', 'course' => 'hold'])
        ->assertRedirect('/order');

    expect(Courses::$remembered)->toBe(['abc' => 'hold']);
});

it('sends the order to the kitchen only for a table', function(): void {
    $this->withHeader('X-Inertia', 'true')
        ->post(route('igniter.theme.dinein.kitchen'))
        ->assertRedirect();

    expect(session('error'))->toBe('igniterlabs.dinein::default.alert_table_required')
        ->and(Tabs::$sent)->toBeNull();
});

it('sends the order to the kitchen', function(): void {
    Location::updateOrderType('dinein');
    Tabs::$order = Order::factory()->create(['location_id' => $this->location->getKey()]);
    // Without the extension there is no dine-in order type to schedule a new order against.
    $manager = Mockery::mock(resolve(OrderManager::class))->makePartial();
    $manager->shouldReceive('loadOrder')->andReturn(Order::factory()->make(['location_id' => $this->location->getKey()]));
    app()->instance(OrderManager::class, $manager);
    session([Seating::PAYING_BILL => true]);

    $this->post(route('igniter.theme.dinein.kitchen'), [
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'email' => 'jane@example.test',
        'telephone' => '07700 900000',
        'termsAgreed' => 1,
        'payment' => 'cod',
    ])->assertRedirect(StorefrontRoutes::order());

    expect(Tabs::$sent)->toMatchArray(['first_name' => 'Jane'])
        ->and(Tabs::$sent)->not->toHaveKey('payment')
        ->and(session()->has(Seating::PAYING_BILL))->toBeFalse();
});

it('asks staff for the bill or the waiter', function(string $kind, string $message): void {
    $this->from('/order')
        ->post(route('igniter.theme.dinein.request'), ['kind' => $kind])
        ->assertRedirect('/order');

    expect(Tabs::$requests)->toBe([$kind])
        ->and(flash()->messages()->pluck('message')->implode(' '))->toContain($message);
})->with([
    'bill' => ['bill', 'alert_bill_requested'],
    'waiter' => ['waiter', 'alert_request_sent'],
]);

it('pays only an open bill at a table', function(): void {
    $inertia = $this->withHeader('X-Inertia', 'true');

    $inertia->post(route('igniter.theme.dinein.pay'))->assertRedirect();
    expect(session('error'))->toBe('igniterlabs.dinein::default.alert_table_required');

    Location::updateOrderType('dinein');

    $inertia->post(route('igniter.theme.dinein.pay'))->assertRedirect();
    expect(session('error'))->toBe('igniterlabs.dinein::default.alert_tab_not_open');
});

it('takes the open bill to checkout', function(): void {
    // A basket with dishes in it is kept, so the bill is not loaded over it.
    addMenuToCart();
    fakeDineInTabsTable();
    Location::updateOrderType('dinein');
    $area = DiningArea::factory()->create(['location_id' => $this->location->getKey(), 'name' => 'Hall']);
    $table = DiningTable::factory()->create(['dining_area_id' => $area->getKey(), 'is_enabled' => true]);
    $order = Order::factory()->create(['location_id' => $this->location->getKey(), 'order_total' => 30, 'processed' => 0]);
    Tab::$tabs[] = new Tab(dining_table_id: (int)$table->getKey(), order: $order);
    session([Seating::TABLE => (int)$table->getKey()]);

    $this->post(route('igniter.theme.dinein.pay'))
        ->assertRedirect(route('igniter.theme.checkout.checkout'));
});
