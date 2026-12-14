<?php

declare(strict_types=1);

namespace Igniter\Storefront\Tests\Fakes;

use Igniter\Cart\CartCondition;

/**
 * Stands in for the igniterlabs.loyaltypoints cart condition, which is not installed in the test app.
 */
class LoyaltyCondition extends CartCondition
{
    public ?int $priority = 250;
}
