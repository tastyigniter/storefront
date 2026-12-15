<?php

declare(strict_types=1);

/*
 * Stand-ins for the igniterlabs.dinein extension, which is not installed in the test app.
 * They cover only what the storefront calls; tests set their state directly.
 * BillPayment lives in DineInBillPayment.php so a test can run without it first.
 */

namespace IgniterLabs\DineIn\Support {
    use Igniter\Cart\Models\Order;
    use Igniter\Reservation\Models\DiningTable;

    if (!class_exists(Seating::class)) {
        class Seating
        {
            public const string AREA = 'igniterlabs_dinein.area_id';

            public const string TABLE = 'igniterlabs_dinein.table_id';

            public const string PAYING_BILL = 'igniterlabs_dinein.paying_bill';

            public static function payingBill(): bool
            {
                return (bool)session(self::PAYING_BILL);
            }

            public static function tableId(): int
            {
                return (int)session(self::TABLE);
            }
        }
    }

    if (!class_exists(GuestCount::class)) {
        class GuestCount
        {
            public static function fits(DiningTable $table, int $count): bool
            {
                return $count <= (int)$table->max_capacity;
            }
        }
    }

    if (!class_exists(AreaMenus::class)) {
        class AreaMenus
        {
            /** @var list<int> */
            public static array $applied = [];

            public static function apply(int $areaId): void
            {
                self::$applied[] = $areaId;
            }
        }
    }

    if (!class_exists(Courses::class)) {
        class Courses
        {
            /** @var array<string, string> */
            public static array $remembered = [];

            public static function remember(string $rowId, string $course): void
            {
                self::$remembered[$rowId] = $course;
            }
        }
    }

    if (!class_exists(Tabs::class)) {
        class Tabs
        {
            /** @var list<int> */
            public static array $joined = [];

            /** @var list<string> */
            public static array $requests = [];

            public static ?array $sent = null;

            public static ?Order $order = null;

            public static function join(int $tableId): void
            {
                self::$joined[] = $tableId;
            }

            public static function sendToKitchen(array $data): Order
            {
                self::$sent = $data;

                return self::$order;
            }

            public static function request(string $kind): void
            {
                self::$requests[] = $kind;
            }

            public static function reset(): void
            {
                self::$joined = [];
                self::$requests = [];
                self::$sent = null;
                self::$order = null;
                Courses::$remembered = [];
                AreaMenus::$applied = [];
            }
        }
    }
}

namespace IgniterLabs\DineIn\Models {
    use Illuminate\Support\Collection;

    if (!class_exists(Tab::class)) {
        class Tab
        {
            public const string OPEN = 'open';

            public const string BILL_REQUESTED = 'bill_requested';

            /** @var list<self> */
            public static array $tabs = [];

            /**
             * @param list<array{kind: string, acknowledged_at: ?string}> $requestRows
             */
            public function __construct(
                public int $dining_table_id = 0,
                public string $status = self::OPEN,
                public mixed $order = null,
                public int|string $guest_count = 0,
                public array $requestRows = [],
            ) {}

            public static function query(): FakeQuery
            {
                return new FakeQuery(collect(self::$tabs)->map(fn(self $tab): array => [
                    'dining_table_id' => $tab->dining_table_id,
                    'status' => $tab->status,
                ]));
            }

            public static function seatedAt(int $tableId): ?self
            {
                return collect(self::$tabs)->first(fn(self $tab): bool => $tab->dining_table_id === $tableId
                    && in_array($tab->status, [self::OPEN, self::BILL_REQUESTED], true));
            }

            public static function forOrder(int $orderId): ?self
            {
                return collect(self::$tabs)->first(fn(self $tab): bool => (int)$tab->order?->getKey() === $orderId);
            }

            public function requests(): FakeQuery
            {
                return new FakeQuery(collect($this->requestRows));
            }
        }
    }

    if (!class_exists(FakeQuery::class)) {
        class FakeQuery
        {
            public function __construct(protected Collection $rows) {}

            public function whereIn(string $column, array $values): self
            {
                return new self($this->rows->filter(fn(array $row): bool => in_array($row[$column], $values)));
            }

            public function whereNull(string $column): self
            {
                return new self($this->rows->filter(fn(array $row): bool => $row[$column] === null));
            }

            public function pluck(string $column): Collection
            {
                return $this->rows->pluck($column)->values();
            }
        }
    }
}

namespace IgniterLabs\DineIn\View {
    use Igniter\Cart\Models\Order;

    if (!class_exists(TabStatus::class)) {
        class TabStatus
        {
            public static function forOrder(Order $order): array
            {
                return ['order' => (int)$order->getKey(), 'status' => 'open'];
            }
        }
    }
}

namespace Igniter\Storefront\Tests\Fakes {
    use Illuminate\Support\Facades\Schema;
    use Mockery;

    /**
     * Decide whether Schema::hasTable() sees the dine-in extension's tabs table for the rest of the test.
     */
    function fakeDineInTabsTable(bool $exists = true): void
    {
        $builder = app('db')->connection()->getSchemaBuilder();
        $mock = Mockery::mock($builder)->makePartial();
        $mock->shouldReceive('hasTable')->andReturnUsing(fn(string $table): bool => $table === 'dinein_tabs' ? $exists : $builder->hasTable($table));
        Schema::swap($mock);
    }
}
