<?php

declare(strict_types=1);

namespace Igniter\Storefront\Tests\Http\Controllers\Account;

use Igniter\Cart\Models\Order;
use Igniter\Reservation\Models\Reservation;
use Igniter\Storefront\Tests\TestCase;
use Igniter\System\Mail\AnonymousTemplateMailable;
use Igniter\System\Models\Settings;
use Igniter\User\Actions\RegisterCustomer;
use Igniter\User\Facades\Auth;
use Igniter\User\Models\Address;
use Igniter\User\Models\Customer;
use Igniter\User\Models\CustomerGroup;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;

function registration(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'email' => 'jane@example.test',
        'password' => 'secret-123',
        'password_confirmation' => 'secret-123',
        'telephone' => '07700900000',
        'newsletter' => true,
    ], $overrides);
}

beforeEach(function(): void {
    Mail::fake();
});

it('shows the register page', function(): void {
    $this->get(route('igniter.theme.account.register'))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page
            ->component('Account/Register')
            ->where('registrationAllowed', true));
});

it('registers an approved customer who must verify their email before signing in', function(): void {
    CustomerGroup::getDefault()?->update(['approval' => 0]);

    $this->post(route('igniter.theme.account.register'), registration())
        ->assertRedirect(route('igniter.theme.account.login'))
        ->assertSessionHas('success', 'alert.check_email');

    $customer = Customer::query()->whereEmail('jane@example.test')->first();
    expect($customer)->not->toBeNull()
        ->and($customer->is_activated)->toBeTrue()
        ->and($customer->hasVerifiedEmail())->toBeFalse()
        ->and($customer->activation_code)->not->toBeEmpty()
        ->and(Auth::check())->toBeFalse();

    Mail::assertQueued(AnonymousTemplateMailable::class, fn($mail): bool => $mail->getTemplateCode() === 'igniter.user::mail.activation'
        && str_starts_with($mail->viewData['account_activation_link'], route('igniter.theme.account.register').'?code=')
        && hash('sha256', str($mail->viewData['account_activation_link'])->after('?code=')->toString()) === $customer->activation_code);
});

it('does not claim guest orders or sign in when registering with their email address', function(bool $requiresApproval): void {
    CustomerGroup::getDefault()?->update(['approval' => (int)$requiresApproval]);
    $address = Address::factory()->create(['customer_id' => null]);
    $order = Order::factory()->create(['customer_id' => null, 'email' => 'jane@example.test', 'address_id' => $address->getKey()]);
    $reservation = Reservation::factory()->create(['customer_id' => null, 'email' => 'jane@example.test']);

    $this->post(route('igniter.theme.account.register'), registration())
        ->assertRedirect(route('igniter.theme.account.login'));

    expect(Auth::check())->toBeFalse()
        ->and($order->fresh()->customer_id)->toBeNull()
        ->and($reservation->fresh()->customer_id)->toBeNull()
        ->and($address->fresh()->customer_id)->toBeNull();
})->with([
    'group without approval' => [false],
    'group with approval' => [true],
]);

it('asks the customer to activate when the group needs approval', function(): void {
    CustomerGroup::getDefault()?->update(['approval' => 1]);

    $this->post(route('igniter.theme.account.register'), registration())
        ->assertRedirect(route('igniter.theme.account.login'))
        ->assertSessionHas('success', 'alert.check_email');

    $customer = Customer::query()->whereEmail('jane@example.test')->first();
    expect((bool)$customer->is_activated)->toBeFalse()
        ->and($customer->activation_code)->not->toBeEmpty();
});

it('refuses to register when registration is turned off', function(): void {
    Settings::set('allow_registration', 0);

    $this->from(route('igniter.theme.account.register'))
        ->post(route('igniter.theme.account.register'), registration())
        ->assertRedirect(route('igniter.theme.account.register'))
        ->assertSessionHasErrors('form');

    expect(Customer::query()->whereEmail('jane@example.test')->exists())->toBeFalse();
});

it('validates the register form', function(): void {
    Customer::factory()->create(['email' => 'taken@example.test']);

    $this->post(route('igniter.theme.account.register'), registration([
        'email' => 'taken@example.test',
        'password_confirmation' => 'different',
    ]))->assertSessionHasErrors(['email', 'password']);
});

it('verifies the email, claims guest orders and signs in an approved customer from the emailed link', function(): void {
    $order = Order::factory()->create(['customer_id' => null, 'email' => 'jane@example.test']);
    $customer = Customer::factory()->create([
        'email' => 'jane@example.test', 'is_activated' => true, 'status' => true, 'email_verified_at' => null,
    ]);
    $code = $customer->generateEmailVerificationCode();

    // The link is opened in the browser that registered, which is what proves account ownership.
    asRegistrant($customer)->get(route('igniter.theme.account.register', ['code' => $code]))
        ->assertRedirect(route('igniter.theme.account.account'))
        ->assertSessionHas('success', 'alert.account_ready');

    expect($customer->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and($order->fresh()->customer_id)->toBe($customer->getKey())
        ->and(Auth::customer()?->getKey())->toBe($customer->getKey());
});

it('verifies the email but does not sign in a customer awaiting approval', function(): void {
    $customer = Customer::factory()->create(['is_activated' => false, 'status' => true, 'email_verified_at' => null]);
    $code = $customer->generateEmailVerificationCode();

    asRegistrant($customer)->get(route('igniter.theme.account.register', ['code' => $code]))
        ->assertRedirect(route('igniter.theme.account.login'))
        ->assertSessionHas('success', lang('igniter.user::default.login.alert_account_pending_approval'));

    expect($customer->fresh())
        ->hasVerifiedEmail()->toBeTrue()
        ->is_activated->toBeFalse()
        ->and(Auth::check())->toBeFalse();
});

it('asks for the account password when the link is opened in another browser', function(): void {
    $customer = Customer::factory()->create(['is_activated' => true, 'status' => true, 'email_verified_at' => null]);
    $code = $customer->generateEmailVerificationCode();

    $this->get(route('igniter.theme.account.register', ['code' => $code]))
        ->assertOk()
        ->assertInertia(fn(AssertableInertia $page): AssertableInertia => $page
            ->component('Account/VerifyEmail')
            ->where('code', $code));

    expect($customer->fresh()->hasVerifiedEmail())->toBeFalse()
        ->and(Auth::check())->toBeFalse();
});

it('verifies the email, claims guest orders and signs in with the account password from another browser', function(): void {
    $order = Order::factory()->create(['customer_id' => null, 'email' => 'jane@example.test']);
    $customer = Customer::factory()->create([
        'email' => 'jane@example.test', 'is_activated' => true, 'status' => true, 'email_verified_at' => null,
    ]);
    $code = $customer->generateEmailVerificationCode();

    $this->post(route('igniter.theme.account.verification.verify'), ['code' => $code, 'password' => 'password'])
        ->assertRedirect(route('igniter.theme.account.account'))
        ->assertSessionHas('success', 'alert.account_ready');

    expect($customer->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and($order->fresh()->customer_id)->toBe($customer->getKey())
        ->and(Auth::customer()?->getKey())->toBe($customer->getKey());
});

it('does not verify the email with a wrong account password', function(): void {
    $order = Order::factory()->create(['customer_id' => null, 'email' => 'jane@example.test']);
    $customer = Customer::factory()->create([
        'email' => 'jane@example.test', 'is_activated' => true, 'status' => true, 'email_verified_at' => null,
    ]);
    $code = $customer->generateEmailVerificationCode();
    $verifyPage = route('igniter.theme.account.register', ['code' => $code]);

    $this->from($verifyPage)
        ->post(route('igniter.theme.account.verification.verify'), ['code' => $code, 'password' => 'not-the-password'])
        ->assertRedirect($verifyPage)
        ->assertSessionHasErrors(['form' => lang('igniter.user::default.reset.alert_activation_failed')]);

    $this->post(route('igniter.theme.account.verification.verify'), ['code' => $code])
        ->assertSessionHasErrors('password');

    expect($customer->fresh()->hasVerifiedEmail())->toBeFalse()
        ->and($order->fresh()->customer_id)->toBeNull()
        ->and(Auth::check())->toBeFalse();
});

it('verifies the email with the account password but does not sign in a customer awaiting approval', function(): void {
    $customer = Customer::factory()->create(['is_activated' => false, 'status' => true, 'email_verified_at' => null]);
    $code = $customer->generateEmailVerificationCode();

    $this->post(route('igniter.theme.account.verification.verify'), ['code' => $code, 'password' => 'password'])
        ->assertRedirect(route('igniter.theme.account.login'))
        ->assertSessionHas('success', lang('igniter.user::default.login.alert_account_pending_approval'));

    expect($customer->fresh()->hasVerifiedEmail())->toBeTrue()
        ->and(Auth::check())->toBeFalse();
});

it('shows an error for an invalid or expired verification link', function(): void {
    $customer = Customer::factory()->create(['email_verified_at' => null]);
    $code = $customer->generateEmailVerificationCode();
    $this->travel(Customer::EMAIL_VERIFICATION_EXPIRE_DAYS + 1)->days();

    $this->from(route('igniter.theme.account.login'))
        ->get(route('igniter.theme.account.register', ['code' => $code]))
        ->assertRedirect(route('igniter.theme.account.login'))
        ->assertSessionHasErrors(['form' => lang('igniter.user::default.reset.alert_verification_expired')]);

    $this->from(route('igniter.theme.account.login'))
        ->get(route('igniter.theme.account.register', ['code' => 'not-a-code']))
        ->assertSessionHasErrors(['form' => lang('igniter.user::default.reset.alert_activation_failed')]);

    expect($customer->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('sends social sign-ups to the storefront register page to verify their email', function(): void {
    expect(Event::dispatch('igniter.socialite.emailVerificationLink', ['abc'], true))
        ->toBe(route('igniter.theme.account.register').'?code=abc');
});

/**
 * Marks the test browser as the one that registered the customer, as registering does.
 */
function asRegistrant(Customer $customer): TestCase
{
    return test()->withSession([RegisterCustomer::REGISTRANT_SESSION_KEY => [
        'id' => $customer->getKey(),
        'email' => hash('sha256', strtolower((string)$customer->email)),
    ]]);
}
