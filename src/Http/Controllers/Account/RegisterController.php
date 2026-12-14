<?php

declare(strict_types=1);

namespace Igniter\Storefront\Http\Controllers\Account;

use Igniter\Storefront\Actions\ManageAccount;
use Igniter\Storefront\Http\Concerns\RedirectsFailures;
use Igniter\Storefront\Http\Concerns\ResolvesStorefrontPage;
use Igniter\Storefront\Http\Requests\RegisterRequest;
use Igniter\Storefront\Storefront;
use Igniter\User\Actions\RegisterCustomer;
use Igniter\User\Facades\Auth;
use Igniter\User\Models\Customer;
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
            $code = (string)$request->query('code');

            // Anyone can register with someone else's email address, so a link opened
            // in another browser only verifies once the account password is entered.
            if (resolve(RegisterCustomer::class)->requiresPasswordToActivate($code)) {
                return Inertia::render('Account/VerifyEmail', [
                    'code' => $code,
                ]);
            }

            return $this->attempt(fn(): RedirectResponse => $this->activated($action->activate($code)));
        }

        return Inertia::render('Account/Register', [
            'registrationAllowed' => (bool)setting('allow_registration', true),
        ]);
    }

    public function verify(Request $request, ManageAccount $action): mixed
    {
        $request->validate([
            'code' => ['required', 'string'],
            'password' => ['required', 'string', 'max:255'],
        ], [], [
            'password' => lang('igniter.user::default.login.label_password'),
        ]);

        return $this->attempt(fn(): RedirectResponse => $this->activated(
            $action->activate((string)$request->input('code'), (string)$request->input('password')),
        ));
    }

    protected function activated(Customer $customer): RedirectResponse
    {
        // Customers awaiting approval are verified but not signed in.
        return Auth::check() && Auth::customer()?->getKey() === $customer->getKey()
            ? redirect()->route('igniter.theme.account.account')->with('success', Storefront::lang('alert.account_ready'))
            : redirect()->route('igniter.theme.account.login')->with('success', lang('igniter.user::default.login.alert_account_pending_approval'));
    }

    public function store(RegisterRequest $request, ManageAccount $action): mixed
    {
        return $this->attempt(function() use ($request, $action) {
            $action->register($request->validated());

            return redirect()->route('igniter.theme.account.login')->with('success', Storefront::lang('alert.check_email'));
        });
    }
}
