<?php

declare(strict_types=1);

namespace Igniter\Storefront\Http\Controllers\Account;

use Igniter\Storefront\Actions\ManageAccount;
use Igniter\Storefront\Http\Concerns\RedirectsFailures;
use Igniter\Storefront\Http\Concerns\ResolvesStorefrontPage;
use Igniter\Storefront\Http\Requests\RegisterRequest;
use Igniter\Storefront\Storefront;
use Igniter\User\Facades\Auth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RegisterController
{
    use RedirectsFailures;
    use ResolvesStorefrontPage;

    public function index(Request $request, ManageAccount $action): Response|RedirectResponse
    {
        if ($request->filled('code')) {
            return $this->attempt(function() use ($request, $action): RedirectResponse {
                $customer = $action->activate((string)$request->query('code'));

                // Customers awaiting approval are verified but not signed in.
                return Auth::check() && Auth::customer()?->getKey() === $customer->getKey()
                    ? redirect()->route('igniter.theme.account.account')->with('success', Storefront::lang('alert.account_ready'))
                    : redirect()->route('igniter.theme.account.login')->with('success', lang('igniter.user::default.login.alert_account_pending_approval'));
            });
        }

        return Inertia::render('Account/Register', [
            'registrationAllowed' => (bool)setting('allow_registration', true),
        ]);
    }

    public function store(RegisterRequest $request, ManageAccount $action): mixed
    {
        return $this->attempt(function() use ($request, $action) {
            $action->register($request->validated());

            return redirect()->route('igniter.theme.account.login')->with('success', Storefront::lang('alert.check_email'));
        });
    }
}
