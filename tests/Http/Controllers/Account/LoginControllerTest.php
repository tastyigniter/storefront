<?php

declare(strict_types=1);

namespace Igniter\Storefront\Tests\Http\Controllers\Account;

use Igniter\System\Mail\AnonymousTemplateMailable;
use Igniter\System\Models\Settings;
use Igniter\User\Facades\Auth;
use Igniter\User\Models\Customer;
use Igniter\User\Models\CustomerGroup;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia;

it('shows the login page', function(): void {
    $this->get(route('igniter.theme.account.login'))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page
            ->component('Account/Login')
            ->where('registrationAllowed', true));
});

it('says when registration is turned off', function(): void {
    Settings::set('allow_registration', 0);

    $this->get(route('igniter.theme.account.login'))
        ->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page->where('registrationAllowed', false));
});

it('signs a customer in and sends them to their account', function(): void {
    $customer = Customer::factory()->create(['email' => 'jane@example.test', 'is_activated' => true]);

    $this->post(route('igniter.theme.account.login'), [
        'email' => 'jane@example.test',
        'password' => 'password',
    ])->assertRedirect(route('igniter.theme.account.account'));

    expect(Auth::customer()?->getKey())->toBe($customer->getKey());
});

it('shows an error when the password is wrong', function(): void {
    Customer::factory()->create(['email' => 'jane@example.test', 'is_activated' => true]);

    $this->from(route('igniter.theme.account.login'))
        ->post(route('igniter.theme.account.login'), [
            'email' => 'jane@example.test',
            'password' => 'not-the-password',
        ])
        ->assertRedirect(route('igniter.theme.account.login'))
        ->assertSessionHasErrors();

    expect(Auth::check())->toBeFalse();
});

it('validates the login form', function(): void {
    $this->post(route('igniter.theme.account.login'), [])
        ->assertSessionHasErrors(['email', 'password']);
});

it('signs the customer out', function(): void {
    actingAsCustomer();

    $this->post(route('igniter.theme.account.logout'))
        ->assertRedirect(route('igniter.theme.home'));

    expect(Auth::check())->toBeFalse();
});

it('refuses to sign in a customer whose email is not verified and offers a new link', function(): void {
    Customer::factory()->create(['email' => 'jane@example.test', 'is_activated' => true, 'email_verified_at' => null]);

    $this->from(route('igniter.theme.account.login'))
        ->post(route('igniter.theme.account.login'), [
            'email' => 'jane@example.test',
            'password' => 'password',
        ])
        ->assertRedirect(route('igniter.theme.account.login'))
        ->assertSessionHasErrors([
            'form' => lang('igniter.user::default.login.alert_email_not_verified'),
            'unverified' => '1',
        ]);

    expect(Auth::check())->toBeFalse();
});

it('tells a customer awaiting approval that the account is not approved yet', function(): void {
    $group = CustomerGroup::factory()->create(['approval' => true]);
    Customer::factory()->create([
        'email' => 'jane@example.test',
        'customer_group_id' => $group->getKey(),
        'is_activated' => false,
        'status' => true,
        'email_verified_at' => now(),
    ]);

    $this->from(route('igniter.theme.account.login'))
        ->post(route('igniter.theme.account.login'), [
            'email' => 'jane@example.test',
            'password' => 'password',
        ])
        ->assertRedirect(route('igniter.theme.account.login'))
        ->assertSessionHasErrors([
            'form' => 'Your account is awaiting approval. You can sign in once the site administrator approves it.',
        ])
        ->assertSessionDoesntHaveErrors('unverified');

    expect(Auth::check())->toBeFalse();
});

it('sends a new verification link to an unverified customer', function(): void {
    Mail::fake();
    config(['igniter-auth.timeboxDuration' => 0]);
    RateLimiter::clear('igniter.user.verify-email:'.hash('sha256', 'jane@example.test'));
    RateLimiter::clear('igniter.user.verify-email-ip:127.0.0.1');
    $customer = Customer::factory()->create(['email' => 'jane@example.test', 'status' => true, 'email_verified_at' => null]);

    $this->from(route('igniter.theme.account.login'))
        ->post(route('igniter.theme.account.verification.resend'), ['email' => 'jane@example.test'])
        ->assertRedirect(route('igniter.theme.account.login'))
        ->assertSessionHas('success', lang('igniter.user::default.login.alert_verification_sent'));

    $hash = $customer->fresh()->activation_code;
    Mail::assertQueued(AnonymousTemplateMailable::class, fn($mail): bool => $mail->getTemplateCode() === 'igniter.user::mail.activation'
        && str_starts_with($mail->viewData['account_activation_link'], route('igniter.theme.account.register').'?code=')
        && hash('sha256', str($mail->viewData['account_activation_link'])->after('?code=')->toString()) === $hash);
});

it('answers the same for an unknown email and limits resends', function(): void {
    Mail::fake();
    config(['igniter-auth.timeboxDuration' => 0]);
    RateLimiter::clear('igniter.user.verify-email:'.hash('sha256', 'nobody@example.test'));
    RateLimiter::clear('igniter.user.verify-email-ip:127.0.0.1');

    $this->from(route('igniter.theme.account.login'))
        ->post(route('igniter.theme.account.verification.resend'), ['email' => 'nobody@example.test'])
        ->assertSessionHas('success', lang('igniter.user::default.login.alert_verification_sent'));

    $this->from(route('igniter.theme.account.login'))
        ->post(route('igniter.theme.account.verification.resend'), ['email' => 'nobody@example.test'])
        ->assertSessionHasErrors(['form' => lang('igniter.user::default.login.alert_verification_throttled')]);

    Mail::assertNothingQueued();
});

it('validates the resend verification form', function(): void {
    $this->post(route('igniter.theme.account.verification.resend'), ['email' => 'not-an-email'])
        ->assertSessionHasErrors('email');
});
