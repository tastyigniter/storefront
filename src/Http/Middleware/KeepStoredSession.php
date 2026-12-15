<?php

declare(strict_types=1);

namespace Igniter\Storefront\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For lookups that only read: save the session as it is stored now, not the copy read when the request began.
 *
 * Address suggestions are still being fetched when the customer submits the address. Without this, the lookup
 * finishes after the submission and writes back its older copy, losing what the submission saved (the address
 * and the message for the next page), or uses up that message by ageing it.
 */
class KeepStoredSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->hasSession()) {
            $session = $request->session();
            $session->flush();
            $session->start();
            $session->reflash();
        }

        return $response;
    }
}
