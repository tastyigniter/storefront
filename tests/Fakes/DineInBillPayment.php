<?php

declare(strict_types=1);

/*
 * Stand-in for the dine-in extension's bill payment helper. Kept apart from DineIn.php
 * so a test can pay a bill without it before this file is loaded.
 */

namespace IgniterLabs\DineIn\Support;

use Igniter\Cart\Models\Order;

if (!class_exists(BillPayment::class)) {
    class BillPayment
    {
        /** @var list<int> */
        public static array $carted = [];

        public static function putInCart(Order $order): void
        {
            self::$carted[] = (int)$order->getKey();
        }
    }
}
