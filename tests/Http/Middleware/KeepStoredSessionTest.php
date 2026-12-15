<?php

declare(strict_types=1);

namespace Igniter\Storefront\Tests\Http\Middleware;

use Igniter\Storefront\Http\Middleware\KeepStoredSession;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpFoundation\Response;

function storedSession(ArraySessionHandler $handler, string $id): Store
{
    $session = new Store('test', $handler, $id);
    $session->start();

    return $session;
}

it('saves what another request stored meanwhile, keeping its message for the next page', function(): void {
    $handler = new ArraySessionHandler(10);
    $id = str_repeat('a', 40);
    $first = storedSession($handler, $id);
    $first->put('position', 'old address');
    $first->save();

    // The lookup starts with the stored copy.
    $lookup = storedSession($handler, $id);
    $request = Request::create('/fulfillment/suggestions');
    $request->setLaravelSession($lookup);

    $response = (new KeepStoredSession)->handle($request, function() use ($handler, $id): Response {
        // The address is submitted while the lookup is still running.
        $submission = storedSession($handler, $id);
        $submission->put('position', 'new address');
        $submission->forget('area');
        $submission->flash('error', "Sorry, we don't deliver to your address yet.");
        $submission->save();

        return new Response('{}');
    });
    // StartSession saves the lookup's session after the response.
    $lookup->save();

    $next = storedSession($handler, $id);
    expect($response->getContent())->toBe('{}')
        ->and($next->get('position'))->toBe('new address')
        ->and($next->get('error'))->toBe("Sorry, we don't deliver to your address yet.");
});

it('leaves a request without a session alone', function(): void {
    $response = (new KeepStoredSession)->handle(Request::create('/fulfillment/place'), fn(): Response => new Response('ok'));

    expect($response->getContent())->toBe('ok');
});
