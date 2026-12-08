<?php

declare(strict_types=1);

namespace Igniter\Storefront\Tests\Http\Controllers;

use Igniter\Local\Facades\Location;
use Igniter\Local\Models\Location as LocationModel;
use Igniter\Local\Models\ReviewSettings;
use Igniter\Main\Classes\BlockManager;
use Igniter\Main\Models\ThemePage;
use Igniter\Reservation\Models\DiningArea;
use Igniter\Reservation\Models\DiningTable;
use Igniter\Reservation\Models\Reservation;
use Igniter\Reservation\Models\ReservationTableHold;
use Igniter\Storefront\Actions\PlaceReservation;
use Igniter\Storefront\Blocks\StorefrontBlocks;
use Igniter\User\Models\Customer;
use Illuminate\Support\Once;
use Inertia\Testing\AssertableInertia;
use RuntimeException;

function booking(array $overrides = []): array
{
    return array_merge([
        'guest' => 2,
        'date' => now()->addDays(2)->toDateString(),
        'time' => '12:00',
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'email' => 'jane@example.test',
        'telephone' => '07700900000',
        'comment' => 'Window seat please',
    ], $overrides);
}

beforeEach(function(): void {
    $this->travelTo(now()->setTime(9, 0));
    $this->location = currentLocation();
    // Bookings are only taken when a table can be given (automatic assignment is on by default)
    $this->diningArea = DiningArea::factory()->create(['location_id' => $this->location->getKey()]);
    $this->table = DiningTable::factory()->create([
        'dining_area_id' => $this->diningArea->getKey(),
        'name' => 'Window',
        'min_capacity' => 1,
        'max_capacity' => 20,
        'is_selectable' => true,
    ]);
});

function enableTableSelection(LocationModel $location): void
{
    locationSettings($location, 'booking', ['allow_table_selection' => 1, 'stay_time' => 60, 'table_hold_minutes' => 10]);
}

it('shows the booking page with the schedule', function(): void {
    $this->get(route('igniter.theme.booking', ['guests' => 4]))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page
            ->component('Booking/Index')
            ->where('schedule.guests', 4)
            ->has('schedule.availableDates')
            ->has('schedule.times'));
});

it('sends customers home when there is no location to book', function(): void {
    LocationModel::query()->delete();
    Location::resetSession();
    (fn(): null => $this->model = null)->call(resolve('location'));

    $this->get(route('igniter.theme.booking'))
        ->assertRedirect(route('igniter.theme.home'))
        ->assertSessionHas('error', 'alert.choose_location_booking');
});

it('books a table', function(): void {
    $response = $this->post(route('igniter.theme.booking.store'), booking());

    $reservation = Reservation::query()->where('email', 'jane@example.test')->first();
    expect($reservation)->not->toBeNull()
        ->and($reservation->guest_num)->toBe(2)
        ->and($reservation->comment)->toBe('Window seat please');
    $response->assertRedirect(route('igniter.theme.booking.success', ['hash' => $reservation->hash]));
});

it("books with the signed-in customer's email", function(): void {
    $customer = actingAsCustomer();

    $this->post(route('igniter.theme.booking.store'), booking(['email' => 'other@example.test']));

    expect(Reservation::query()->where('email', $customer->email)->exists())->toBeTrue();
});

it('shows a general error when booking fails', function(): void {
    $this->mock(PlaceReservation::class)->shouldReceive('handle')->andThrow(new RuntimeException('down'));

    $this->from(route('igniter.theme.booking'))
        ->post(route('igniter.theme.booking.store'), booking())
        ->assertSessionHasErrors(['form' => 'alert.something_wrong']);
});

it('rejects dates outside the advance booking window', function(): void {
    $this->post(route('igniter.theme.booking.store'), booking(['date' => now()->subDay()->toDateString()]))
        ->assertSessionHasErrors(['date' => 'alert.date_too_soon']);

    $this->post(route('igniter.theme.booking.store'), booking(['date' => now()->addYears(2)->toDateString()]))
        ->assertSessionHasErrors(['date' => 'alert.date_too_far']);
});

it('shows the booking confirmation', function(): void {
    ReviewSettings::set('allow_reviews', 1);
    $reservation = Reservation::factory()->create([
        'location_id' => $this->location->getKey(),
        'reserve_time' => '19:30:00',
        'guest_num' => 3,
    ]);

    $this->get(route('igniter.theme.booking.success', ['hash' => $reservation->hash]))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page
            ->component('Booking/Success')
            ->where('reservation.guests', 3)
            ->where('reservation.time', '19:30')
            ->where('review.type', 'reservation'));
});

it('returns 404 for an unknown booking', function(): void {
    $this->get(route('igniter.theme.booking.success', ['hash' => 'missing']))->assertNotFound();
});

it('has no booking address at /book', function(): void {
    $this->get('/book')->assertNotFound();
    $this->get('/book/success/abc')->assertNotFound();
});

it('asks a guest to confirm the booking email before cancelling', function(): void {
    locationSettings($this->location, 'booking', ['cancellation_timeout' => 60]);
    $reservation = Reservation::factory()->create([
        'location_id' => $this->location->getKey(),
        'customer_id' => null,
        'email' => 'guest@example.test',
        'reserve_date' => now()->addDays(2)->toDateString(),
        'reserve_time' => '19:30:00',
    ]);

    $this->get(route('igniter.theme.booking.success', ['hash' => $reservation->hash]))
        ->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page
            ->where('reservation.confirmEmail', true)
            ->where('reservation.canCancel', true));

    $this->from(route('igniter.theme.booking.success', ['hash' => $reservation->hash]))
        ->post(route('igniter.theme.reservation.cancel', ['hash' => $reservation->hash]), ['email' => 'wrong@example.test'])
        ->assertSessionHasErrors(['email' => 'alert.cancel_email_mismatch']);

    expect($reservation->fresh()->isCanceled())->toBeFalse();

    $this->from(route('igniter.theme.booking.success', ['hash' => $reservation->hash]))
        ->post(route('igniter.theme.reservation.cancel', ['hash' => $reservation->hash]), ['email' => 'guest@example.test'])
        ->assertSessionHas('success', lang('igniter.reservation::default.alert_cancel_success'));

    expect($reservation->fresh()->isCanceled())->toBeTrue();
});

it('will not cancel a booking that belongs to another customer', function(): void {
    locationSettings($this->location, 'booking', ['cancellation_timeout' => 60]);
    actingAsCustomer();
    $other = Customer::factory()->create();
    $reservation = Reservation::factory()->create([
        'location_id' => $this->location->getKey(),
        'customer_id' => $other->getKey(),
        'email' => 'other@example.test',
        'reserve_date' => now()->addDays(2)->toDateString(),
        'reserve_time' => '19:30:00',
    ]);

    $this->from(route('igniter.theme.home'))
        ->post(route('igniter.theme.reservation.cancel', ['hash' => $reservation->hash]), ['email' => 'other@example.test'])
        ->assertSessionHasErrors(['form' => 'alert.booking_not_found']);

    expect($reservation->fresh()->isCanceled())->toBeFalse();
});

it('lets the customer who booked cancel without treating the email as a mismatch', function(): void {
    locationSettings($this->location, 'booking', ['cancellation_timeout' => 60]);
    $customer = actingAsCustomer();
    $reservation = Reservation::factory()->create([
        'location_id' => $this->location->getKey(),
        'customer_id' => $customer->getKey(),
        'email' => $customer->email,
        'reserve_date' => now()->addDays(2)->toDateString(),
        'reserve_time' => '19:30:00',
    ]);

    $this->from(route('igniter.theme.booking.success', ['hash' => $reservation->hash]))
        ->post(route('igniter.theme.reservation.cancel', ['hash' => $reservation->hash]))
        ->assertSessionHas('success', lang('igniter.reservation::default.alert_cancel_success'));

    expect($reservation->fresh()->isCanceled())->toBeTrue();
});

it('reports a missing or already cancelled booking', function(): void {
    locationSettings($this->location, 'booking', ['cancellation_timeout' => 60]);
    $customer = actingAsCustomer();
    $reservation = Reservation::factory()->create([
        'location_id' => $this->location->getKey(),
        'customer_id' => $customer->getKey(),
        'email' => $customer->email,
        'reserve_date' => now()->addDays(2)->toDateString(),
        'reserve_time' => '19:30:00',
    ]);
    $reservation->markAsCanceled();

    $this->from(route('igniter.theme.home'))
        ->post(route('igniter.theme.reservation.cancel', ['hash' => 'missing']))
        ->assertSessionHasErrors(['form' => 'alert.booking_not_found']);

    $this->from(route('igniter.theme.home'))
        ->post(route('igniter.theme.reservation.cancel', ['hash' => $reservation->hash]))
        ->assertSessionHasErrors(['form' => lang('igniter.reservation::default.alert_cancel_failed')]);
});

it('makes the booking phone optional from the booking form block', function(): void {
    $this->post(route('igniter.theme.booking.store'), booking(['telephone' => '']))
        ->assertSessionHasErrors('telephone');
    // Block settings are read once per request; both requests here share one process.
    Once::flush();

    resolve(BlockManager::class)->registerBlocks('storefront-fixture', StorefrontBlocks::pageBlocks());
    ThemePage::create([
        'theme_code' => 'storefront-fixture',
        'page_code' => 'booking',
        'sections' => [['id' => 's_booking', 'columns' => [['blocks' => [[
            'code' => 'booking-form',
            'settings' => ['telephone_required' => false],
        ]]]]]],
    ]);

    $this->post(route('igniter.theme.booking.store'), booking(['telephone' => '']))
        ->assertSessionHasNoErrors();

    expect(Reservation::query()->where('email', 'jane@example.test')->exists())->toBeTrue();
});

it('turns off table selection on the booking page by default', function(): void {
    $this->get(route('igniter.theme.booking', ['time' => '12:00']))
        ->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page
            ->where('tableSelection.enabled', false)
            ->where('tableSelection.floorPlan', null));
});

it('shows the floor plan once a time is chosen', function(): void {
    enableTableSelection($this->location);

    $this->get(route('igniter.theme.booking', ['guests' => 2]))
        ->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page
            ->where('tableSelection.enabled', true)
            ->where('tableSelection.floorPlan', null));

    $date = now()->addDays(2)->toDateString();
    $this->get(route('igniter.theme.booking', ['date' => $date, 'guests' => 2, 'time' => '12:00']))
        ->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page
            ->where('tableSelection.enabled', true)
            ->where('tableSelection.floorPlan.areas.0.tables.0.id', $this->table->getKey())
            ->where('tableSelection.floorPlan.areas.0.tables.0.available', true)
            ->has('tableSelection.floorPlan.areas.0.viewBox'));
});

it('holds the chosen table and books it', function(): void {
    enableTableSelection($this->location);
    $date = now()->addDays(2)->toDateString();

    $this->post(route('igniter.theme.booking.table-hold'), ['date' => $date, 'time' => '12:00', 'guest' => 2, 'table_id' => $this->table->getKey()])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('igniter.theme.booking', ['date' => $date, 'guests' => 2, 'time' => '12:00']));

    expect(ReservationTableHold::query()->where('dining_table_id', $this->table->getKey())->exists())->toBeTrue();

    $this->post(route('igniter.theme.booking.store'), booking(['date' => $date, 'table_id' => $this->table->getKey()]))
        ->assertSessionHasNoErrors();

    $reservation = Reservation::query()->where('email', 'jane@example.test')->firstOrFail();
    expect($reservation->tables->pluck('id')->all())->toBe([$this->table->getKey()])
        ->and(ReservationTableHold::query()->count())->toBe(0);
});

it('refuses a table another customer is holding', function(): void {
    enableTableSelection($this->location);
    $date = now()->addDays(2)->toDateString();
    ReservationTableHold::factory()->create([
        'location_id' => $this->location->getKey(),
        'dining_table_id' => $this->table->getKey(),
        'token' => 'someone-else',
        'start_at' => make_carbon($date.' 12:00'),
        'end_at' => make_carbon($date.' 13:00'),
    ]);

    $this->post(route('igniter.theme.booking.table-hold'), ['date' => $date, 'time' => '12:00', 'guest' => 2, 'table_id' => $this->table->getKey()])
        ->assertSessionHasErrors('table_id');

    $this->post(route('igniter.theme.booking.store'), booking(['date' => $date, 'table_id' => $this->table->getKey()]))
        ->assertSessionHasErrors('table_id');

    expect(Reservation::query()->where('email', 'jane@example.test')->exists())->toBeFalse();
});

it('releases a held table', function(): void {
    enableTableSelection($this->location);
    $date = now()->addDays(2)->toDateString();

    $this->post(route('igniter.theme.booking.table-hold'), ['date' => $date, 'time' => '12:00', 'guest' => 2, 'table_id' => $this->table->getKey()]);
    $this->delete(route('igniter.theme.booking.table-release'), ['date' => $date, 'time' => '12:00', 'guest' => 2])
        ->assertRedirect();

    expect(ReservationTableHold::query()->count())->toBe(0);
});

it('does not hold tables when table selection is off', function(): void {
    $this->post(route('igniter.theme.booking.table-hold'), [
        'date' => now()->addDays(2)->toDateString(), 'time' => '12:00', 'guest' => 2, 'table_id' => $this->table->getKey(),
    ])->assertNotFound();
});

it('rejects an overlapping booking when the only table is taken', function(): void {
    locationSettings($this->location, 'booking', ['stay_time' => 60]);

    $this->post(route('igniter.theme.booking.store'), booking())->assertSessionHasNoErrors();

    $this->post(route('igniter.theme.booking.store'), booking(['email' => 'second@example.test', 'time' => '12:15']))
        ->assertSessionHasErrors('time');

    expect(Reservation::query()->where('email', 'second@example.test')->exists())->toBeFalse();
});
