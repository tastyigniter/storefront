<?php

declare(strict_types=1);

namespace Igniter\Storefront\Tests\Support;

use Igniter\Cart\Classes\CartConditionManager;
use Igniter\Cart\Classes\CartManager;
use Igniter\Cart\Models\CartSettings;
use Igniter\Storefront\Support\LoyaltyRedeem;
use Igniter\Storefront\Tests\Fakes\LoyaltyCondition;

it('reads the points redeemed before anything else has loaded the cart conditions', function(): void {
    $conditions = resolve(CartConditionManager::class);
    $conditions->listRegisteredConditions();
    $conditions->registerCondition(LoyaltyCondition::class, ['name' => 'loyalty', 'label' => 'Loyalty Points (%s)']);
    CartSettings::set('conditions', [
        ['name' => 'loyalty', 'className' => LoyaltyCondition::class, 'priority' => 250, 'status' => 1],
    ]);
    session()->put('cart-conditions.default.loyalty', ['amount' => 200]);

    expect(app()->resolved(CartManager::class))->toBeFalse()
        ->and(LoyaltyRedeem::applied())->toBe(200.0);
});

it('reads no points when the basket has none redeemed', function(): void {
    expect(LoyaltyRedeem::applied())->toBe(0.0);
});
