<?php

declare(strict_types=1);

namespace Igniter\Storefront\Tests\Support;

require_once __DIR__.'/../Fakes/DineIn.php';

use Igniter\Cart\Classes\CartManager;
use Igniter\Cart\Classes\OrderManager;
use Igniter\Cart\Models\Order;
use Igniter\Flame\Exception\ApplicationException;
use Igniter\Local\Facades\Location;
use Igniter\Reservation\Models\DiningArea;
use Igniter\Reservation\Models\DiningTable;
use Igniter\Reservation\Models\Reservation;
use Igniter\Storefront\Actions\Fulfilment;
use Igniter\Storefront\Http\Concerns\PresentsStorefront;
use Igniter\Storefront\Support\DineInTables;
use IgniterLabs\DineIn\Models\Tab;
use IgniterLabs\DineIn\Support\AreaMenus;
use IgniterLabs\DineIn\Support\BillPayment;
use IgniterLabs\DineIn\Support\Seating;
use IgniterLabs\DineIn\Support\Tabs;
use Illuminate\Support\Facades\Route;

use function Igniter\Storefront\Tests\Fakes\fakeDineInTabsTable;

/**
 * An enabled table in its own dining area at the current location.
 */
function dineInTable(array $attributes = []): DiningTable
{
    $area = DiningArea::factory()->create(['location_id' => Location::getId(), 'name' => 'Hall']);

    return DiningTable::factory()->create(array_merge([
        'dining_area_id' => $area->getKey(),
        'name' => 'Window',
        'min_capacity' => 1,
        'max_capacity' => 4,
        'is_enabled' => true,
    ], $attributes));
}

/**
 * An unpaid order on an open tab at the table, seated in this session.
 */
function openTabBill(DiningTable $table, array $attributes = []): Order
{
    $order = Order::factory()->create(array_merge([
        'location_id' => Location::getId(),
        'order_type' => 'dinein',
        'order_total' => 24.5,
        'processed' => 0,
    ], $attributes));
    Tab::$tabs[] = new Tab(dining_table_id: (int)$table->getKey(), order: $order, guest_count: 3);
    session([Seating::TABLE => (int)$table->getKey()]);

    return $order;
}

beforeEach(function(): void {
    $this->location = currentLocation();
    DineInTables::$enabled = true;
    Tab::$tabs = [];
    Tabs::reset();
});

afterEach(function(): void {
    DineInTables::$enabled = false;
    Tab::$tabs = [];
    Tabs::reset();
});

it('does not prepare a bill without the extension', function(): void {
    DineInTables::$enabled = false;
    session([Seating::PAYING_BILL => true]);

    DineInTables::prepareOpenBillCheckout();

    expect(session(Seating::PAYING_BILL))->toBeTrue();
});

it('stops paying a bill when the table has none open', function(): void {
    fakeDineInTabsTable(false);
    session([Seating::PAYING_BILL => true]);

    DineInTables::prepareOpenBillCheckout();

    expect(session()->has(Seating::PAYING_BILL))->toBeFalse()
        ->and(DineInTables::openBill())->toBeNull();

    fakeDineInTabsTable();
    openTabBill(dineInTable(), ['order_total' => 0]);

    expect(DineInTables::openBill())->toBeNull();
});

it('keeps the basket when it already has dishes in it', function(): void {
    fakeDineInTabsTable();
    openTabBill(dineInTable());
    addMenuToCart();
    session([Seating::PAYING_BILL => true]);

    DineInTables::prepareOpenBillCheckout();

    expect(session()->has(Seating::PAYING_BILL))->toBeFalse()
        ->and(resolve(CartManager::class)->getCart()->count())->toBe(1);
});

it('puts the open bill in the basket by its dishes', function(): void {
    fakeDineInTabsTable();
    $order = openTabBill(dineInTable());

    DineInTables::prepareOpenBillCheckout();

    expect(session(Seating::PAYING_BILL))->toBeTrue()
        ->and(resolve(OrderManager::class)->getCurrentOrderId())->toBe((int)$order->getKey());
});

it('lets the extension put the open bill in the basket', function(): void {
    require_once __DIR__.'/../Fakes/DineInBillPayment.php';
    BillPayment::$carted = [];
    fakeDineInTabsTable();
    $order = openTabBill(dineInTable());

    DineInTables::prepareOpenBillCheckout();

    expect(BillPayment::$carted)->toBe([(int)$order->getKey()])
        ->and(session(Seating::PAYING_BILL))->toBeTrue();
});

it('seats a party that fits the table and joins its tab', function(): void {
    $table = dineInTable();

    expect(fn(): bool => DineInTables::remember((int)$this->location->getKey(), (int)$table->dining_area_id, (int)$table->getKey(), 9))
        ->toThrow(ApplicationException::class, 'alert.guest_count');

    expect(DineInTables::remember((int)$this->location->getKey(), (int)$table->dining_area_id, (int)$table->getKey(), 2))->toBeTrue()
        ->and(session('igniterlabs_dinein.guest_count'))->toBe(2)
        ->and(AreaMenus::$applied)->toBe([(int)$table->dining_area_id])
        ->and(Tabs::$joined)->toBe([(int)$table->getKey()]);
});

it('blocks tables with an open tab', function(): void {
    fakeDineInTabsTable();
    $seated = dineInTable();
    $closed = dineInTable(['name' => 'Door']);
    Tab::$tabs[] = new Tab(dining_table_id: (int)$seated->getKey(), status: Tab::BILL_REQUESTED);
    Tab::$tabs[] = new Tab(dining_table_id: (int)$closed->getKey(), status: 'closed');

    expect(DineInTables::blockedIds([(int)$seated->getKey(), (int)$closed->getKey()]))->toBe([(int)$seated->getKey()]);
});

it('shows the party size and table on a dine-in receipt', function(): void {
    fakeDineInTabsTable();
    $table = dineInTable();
    $order = openTabBill($table);
    $order->setAttribute('dining_table_id', $table->getKey());

    expect(DineInTables::details($order))->toBe(['name' => '#'.$table->getKey(), 'area' => null, 'guests' => '3']);

    Tab::$tabs = [];

    expect(DineInTables::details($order)['guests'])->toBe('');

    fakeDineInTabsTable(false);

    expect(DineInTables::details($order)['guests'])->toBe('');
});

it('lists the requests staff have not answered for a seated table', function(): void {
    fakeDineInTabsTable();
    $table = dineInTable();
    Tab::$tabs[] = new Tab(dining_table_id: (int)$table->getKey(), requestRows: [
        ['kind' => 'water', 'acknowledged_at' => null],
        ['kind' => 'water', 'acknowledged_at' => null],
        ['kind' => 'waiter', 'acknowledged_at' => '2026-01-01 12:00:00'],
    ]);
    session([Seating::AREA => (int)$table->dining_area_id, Seating::TABLE => (int)$table->getKey()]);

    $state = DineInTables::present($this->location);

    expect(DineInTables::pendingRequests((int)$table->getKey()))->toBe(['water'])
        ->and(DineInTables::pendingRequests(0))->toBe([])
        ->and($state['seated'])->toBeTrue()
        ->and($state['requests'])->toBe(['water']);
});

it('keeps the chosen table when the order type changes', function(): void {
    session([Seating::AREA => 3, Seating::TABLE => 7]);

    expect(DineInTables::lockOrderType('collection'))->toBe([3, 7]);

    resolve(Fulfilment::class)->update('collection', true, null, null, null, null);

    expect(Location::orderType())->toBe('collection')
        ->and(session(Seating::TABLE))->toBe(7);

    session()->forget([Seating::AREA, Seating::TABLE]);

    expect(DineInTables::lockOrderType('collection'))->toBe([null, null]);

    session(['igniterlabs_dinein.locked' => true]);

    expect(DineInTables::lockOrderType('dinein'))->toBe([]);
    session()->forget('igniterlabs_dinein.locked');
});

it('shows the tab status on an order and links a completed reservation to preorder', function(): void {
    $presenter = new class
    {
        use PresentsStorefront;

        public function order(Order $order): array
        {
            return $this->orderPayload($order);
        }

        public function preorderUrl(Reservation $reservation): ?string
        {
            return self::reservationPreorderUrl($reservation);
        }
    };
    $order = paidOrder();

    expect($presenter->order($order)['tab'])->toBe(['order' => (int)$order->getKey(), 'status' => 'open']);

    Route::get('dine-in/reservation/{hash}', fn(): string => '')->name('igniterlabs.dinein.reservation');
    Route::getRoutes()->refreshNameLookups();

    $table = dineInTable();
    $reservation = Reservation::factory()->create(['location_id' => $this->location->getKey()]);

    expect($presenter->preorderUrl($reservation))->toBeNull();

    $reservation->addStatusHistory((int)setting('confirmed_reservation_status'));

    expect($presenter->preorderUrl($reservation->fresh()))->toBeNull();

    $reservation->tables()->sync([$table->getKey()]);

    expect($presenter->preorderUrl($reservation->fresh()))->toBe(route('igniterlabs.dinein.reservation', ['hash' => $reservation->hash]));
});
