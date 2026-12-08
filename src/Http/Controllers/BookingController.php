<?php

declare(strict_types=1);

namespace Igniter\Storefront\Http\Controllers;

use Igniter\Flame\Exception\ApplicationException;
use Igniter\Local\Models\Location as LocationModel;
use Igniter\Reservation\Classes\BookingManager;
use Igniter\Reservation\Classes\TableSelection;
use Igniter\Reservation\Exceptions\TableNotAvailableException;
use Igniter\Reservation\Models\Reservation;
use Igniter\Storefront\Actions\PlaceReservation;
use Igniter\Storefront\Http\Concerns\PresentsStorefront;
use Igniter\Storefront\Http\Concerns\RedirectsFailures;
use Igniter\Storefront\Http\Concerns\ResolvesStorefrontPage;
use Igniter\Storefront\Http\Requests\PlaceReservationRequest;
use Igniter\Storefront\Storefront;
use Igniter\Storefront\Support\CancelConfirmation;
use Igniter\Storefront\Support\PageMeta;
use Igniter\Storefront\Support\Reviews;
use Igniter\Storefront\Support\Schedules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BookingController
{
    use PresentsStorefront;
    use RedirectsFailures;
    use ResolvesStorefrontPage;

    public function index(Request $request): Response|RedirectResponse
    {
        $location = $this->location();
        if (!$location instanceof LocationModel) {
            return redirect()->route('igniter.theme.home')->with('error', Storefront::lang('alert.choose_location_booking'));
        }

        $schedule = Schedules::booking(
            $location,
            (string)$request->query('date', now()->toDateString()),
            (int)$request->query('guests', $location->getMinReservationGuestCount() ?: 2),
            $this->tableHoldToken($request),
        );

        return Inertia::render('Booking/Index', [
            'schedule' => $schedule,
            'tableSelection' => fn(): array => $this->tableSelection($request, $location, $schedule),
        ]);
    }

    /** Hold the chosen table for the customer while they fill in their details. */
    public function holdTable(Request $request): RedirectResponse
    {
        $location = $this->location();
        abort_unless($location instanceof LocationModel && $this->bookingManager($location)->tableSelection()->isEnabled(), 404);

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'guest' => ['required', 'integer', 'min:1'],
            'table_id' => ['required', 'integer'],
        ]);

        $redirect = redirect()->route('igniter.theme.booking', [
            'date' => $data['date'],
            'guests' => $data['guest'],
            'time' => $data['time'],
        ]);

        try {
            $this->bookingManager($location)->tableSelection()->hold(
                (int)$data['table_id'],
                make_carbon($data['date'].' '.$data['time']),
                (int)$data['guest'],
                $this->tableHoldToken($request),
            );
        } catch (TableNotAvailableException $exception) {
            return $redirect->withErrors(['table_id' => $exception->getMessage()]);
        }

        return $redirect;
    }

    /** Let go of the customer's held table, e.g. when they choose "no preference". */
    public function releaseTable(Request $request): RedirectResponse
    {
        $location = $this->location();
        if ($location instanceof LocationModel) {
            $this->bookingManager($location)->tableSelection()->release($this->tableHoldToken($request));
        }

        return redirect()->route('igniter.theme.booking', array_filter([
            'date' => $request->input('date'),
            'guests' => $request->input('guest'),
            'time' => $request->input('time'),
        ]));
    }

    public function store(PlaceReservationRequest $request, PlaceReservation $action): mixed
    {
        return $this->attempt(fn(): mixed => $action->handle($request->validated()));
    }

    /**
     * @return array{enabled: bool, floorPlan: array|null}
     */
    protected function tableSelection(Request $request, LocationModel $location, array $schedule): array
    {
        $tableSelection = $this->bookingManager($location)->tableSelection();
        if (!$tableSelection->isEnabled()) {
            return ['enabled' => false, 'floorPlan' => null];
        }

        $time = (string)$request->query('time', '');
        if (!preg_match('/^\d{2}:\d{2}$/', $time) || !in_array($time, $schedule['times'], true)) {
            return ['enabled' => true, 'floorPlan' => null];
        }

        return [
            'enabled' => true,
            'floorPlan' => $tableSelection->floorPlanFor(
                make_carbon($schedule['date'].' '.$time),
                (int)$schedule['guests'],
                $this->tableHoldToken($request),
            ),
        ];
    }

    protected function bookingManager(LocationModel $location): BookingManager
    {
        $manager = resolve(BookingManager::class);
        $manager->useLocation($location);

        return $manager;
    }

    protected function tableHoldToken(Request $request): string
    {
        return TableSelection::holdToken();
    }

    public function success(string $hash): Response
    {
        $reservation = resolve(BookingManager::class)->getReservationByHash($hash);
        abort_unless($reservation instanceof Reservation, 404);
        $reservation->load('location');

        return Inertia::render('Booking/Success', [
            'reservation' => $this->reservationPayload($reservation),
            'review' => Reviews::present('reservation', $reservation),
            'meta' => PageMeta::make(
                PageMeta::line('meta.booking_confirmed', ['id' => $reservation->getKey()]),
                PageMeta::line('meta.booking_success_description'),
            ),
        ]);
    }

    public function cancel(Request $request, string $hash): mixed
    {
        return $this->attempt(function() use ($request, $hash) {
            $reservation = resolve(BookingManager::class)->getReservationByHash($hash);
            if (!$reservation instanceof Reservation) {
                throw new ApplicationException(Storefront::lang('alert.booking_not_found'));
            }

            $reservation->load('location');

            CancelConfirmation::authorize(
                $reservation->customer_id ? (int)$reservation->customer_id : null,
                $request->input('email'),
                $reservation->email,
                Storefront::lang('alert.booking_not_found'),
            );

            if ($reservation->isCanceled() || !$reservation->isCancelable() || !$reservation->markAsCanceled()) {
                throw new ApplicationException(lang('igniter.reservation::default.alert_cancel_failed'));
            }

            return back()->with('success', lang('igniter.reservation::default.alert_cancel_success'));
        });
    }
}
