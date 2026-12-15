<?php

declare(strict_types=1);

use Igniter\Flame\Exception\ApplicationException;
use Igniter\Flame\Exception\FlashException;
use Igniter\Storefront\Storefront;
use Igniter\Storefront\Support\InertiaExceptions;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;

it('flashes application errors for inertia storefront visits', function(): void {
    Route::middleware('web')->get('/storefront-inertia-exception-test', function(): void {
        throw new ApplicationException('Table is required.');
    });

    $response = $this->withHeader('X-Inertia', 'true')
        ->get('/storefront-inertia-exception-test');

    $response->assertRedirect();
    expect(session('error'))->toBe('Table is required.');
});

it('flashes flash exceptions for inertia storefront visits', function(): void {
    Route::middleware('web')->get('/storefront-inertia-flash-test', function(): void {
        throw new FlashException('Kitchen is closed.');
    });

    $this->withHeader('X-Inertia', 'true')
        ->get('/storefront-inertia-flash-test')
        ->assertRedirect();

    expect(session('error'))->toBe('Kitchen is closed.');
});

it('leaves errors outside inertia visits to the app', function(): void {
    Route::middleware('web')->get('/storefront-plain-exception-test', function(): void {
        throw new ApplicationException('Table is required.');
    });
    Route::middleware('web')->get('/storefront-plain-flash-test', function(): void {
        throw new FlashException('Kitchen is closed.');
    });

    $this->get('/storefront-plain-exception-test');
    $this->get('/storefront-plain-flash-test');

    expect(session('error'))->toBeNull();
});

it('leaves validation and client errors to the app', function(): void {
    Route::middleware('web')->get('/storefront-inertia-validation-test', function(): void {
        throw ValidationException::withMessages(['name' => 'Name is required.']);
    });
    Route::middleware('web')->get('/storefront-inertia-missing-test', function(): void {
        abort(404);
    });

    $inertia = $this->withHeader('X-Inertia', 'true');

    $inertia->get('/storefront-inertia-validation-test')->assertSessionHasErrors('name');
    $inertia->get('/storefront-inertia-missing-test')->assertNotFound();

    expect(session('error'))->toBeNull();
});

it('reports unexpected errors and flashes a general message', function(): void {
    Exceptions::fake();
    Route::middleware('web')->get('/storefront-inertia-crash-test', function(): void {
        throw new RuntimeException('database down');
    });

    $this->withHeader('X-Inertia', 'true')
        ->get('/storefront-inertia-crash-test')
        ->assertRedirect();

    Exceptions::assertReported(RuntimeException::class);
    expect(session('error'))->toBe(Storefront::lang('alert.something_wrong'));
});

it('does nothing without an exception handler', function(): void {
    $app = Mockery::mock(Application::class);
    $app->shouldReceive('bound')->with(ExceptionHandler::class)->andReturnFalse();
    $app->shouldNotReceive('make');

    InertiaExceptions::register($app);
});
