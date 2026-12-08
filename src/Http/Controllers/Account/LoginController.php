<?php

declare(strict_types=1);

namespace Igniter\Storefront\Http\Controllers\Account;

use Igniter\Storefront\Actions\ManageAccount;
use Igniter\Storefront\Http\Concerns\RedirectsFailures;
use Igniter\Storefront\Http\Concerns\ResolvesStorefrontPage;
use Igniter\Storefront\Http\Requests\LoginRequest;
use Igniter\Storefront\Support\SocialiteLogin;
use Igniter\User\Exceptions\EmailNotVerifiedException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LoginController
{
    use RedirectsFailures;
    use ResolvesStorefrontPage;

    public function index(): Response
    {
        return Inertia::render('Account/Login', [
            'registrationAllowed' => (bool)setting('allow_registration', true),
            'providers' => SocialiteLogin::links(),
        ]);
    }

    public function store(LoginRequest $request, ManageAccount $action): mixed
    {
        return $this->attempt(function() use ($request, $action) {
            try {
                $action->login($request->validated());
            } catch (EmailNotVerifiedException $exception) {
                // `unverified` tells the login page to offer a new verification email.
                return back()
                    ->withInput($request->only('email'))
                    ->withErrors(['form' => $exception->getMessage(), 'unverified' => '1']);
            }

            return redirect()->intended(route('igniter.theme.account.account'));
        });
    }

    public function resendVerification(Request $request, ManageAccount $action): mixed
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:filter', 'max:96'],
        ]);

        return $this->attempt(function() use ($data, $action): RedirectResponse {
            $action->resendVerification($data['email']);

            return back()->with('success', lang('igniter.user::default.login.alert_verification_sent'));
        });
    }

    public function destroy(ManageAccount $action): RedirectResponse
    {
        $action->logout();

        return redirect()->route('igniter.theme.home');
    }
}
