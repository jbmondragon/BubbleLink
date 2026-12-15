<?php

namespace Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Generates about a year of SYNTHETIC orders for demos and analytics.
 *
 * None of this describes real customers, shops or sales. The patterns are
 * assumptions, listed in documentation/DEMO_DATA.md. Keep both in step.
 *
 * Runs after DatabaseSeeder has created the shops and their services.
 */
class DemoOrderSeeder extends Seeder
{
    private const TARGET_ORDERS = 5000;

    private const NEW_CUSTOMERS = 420;

    private const RANDOM_SEED = 20261215;

    private const DEMO_CUSTOMER_ID = 2;

    /** Demand by weekday, Sunday first. */
    private const WEEKDAY_DEMAND = [1.35, 0.85, 0.75, 0.80, 0.90, 1.05, 1.50];

    /** Tacloban's wettest months are around November to January, when clothes are hard to dry at home. */
    private const MONTH_DEMAND = [1 => 1.20, 1.05, 0.95, 0.88, 0.88, 0.95, 1.0, 1.0, 1.0, 1.05, 1.15, 1.28];

    /** Orders per hour from 6 AM to 9 PM: before work, and after work. */
    private const HOUR_DEMAND = [6 => 3, 7, 10, 10, 8, 6, 5, 4, 4, 5, 6, 9, 10, 8, 5, 3];

    /** Share of orders and typical hours of work, keyed by service id. */
    private const SERVICES = [
        1 => ['share' => 50, 'hours' => 18], // wash, dry, fold
        2 => ['share' => 11, 'hours' => 42], // dry cleaning
        3 => ['share' => 18, 'hours' => 4],  // express wash
        4 => ['share' => 11, 'hours' => 26], // heavy duty wash
        5 => ['share' => 10, 'hours' => 28], // delicate care
    ];

    /** Popularity, working speed (lower is faster), share of orders rejected, and average rating. */
    private const SHOPS = [
        1 => ['popularity' => 16, 'speed' => 1.00, 'rejects' => 0.05, 'rating' => 4.4],
        2 => ['popularity' => 14, 'speed' => 0.75, 'rejects' => 0.06, 'rating' => 4.3],
        3 => ['popularity' => 9, 'speed' => 1.10, 'rejects' => 0.04, 'rating' => 4.5],
        4 => ['popularity' => 8, 'speed' => 1.00, 'rejects' => 0.05, 'rating' => 4.3],
        5 => ['popularity' => 15, 'speed' => 0.85, 'rejects' => 0.03, 'rating' => 4.1],
        6 => ['popularity' => 12, 'speed' => 1.05, 'rejects' => 0.05, 'rating' => 4.5],
        7 => ['popularity' => 7, 'speed' => 1.00, 'rejects' => 0.08, 'rating' => 4.0],
        8 => ['popularity' => 4, 'speed' => 1.20, 'rejects' => 0.04, 'rating' => 4.7],
        9 => ['popularity' => 12, 'speed' => 1.40, 'rejects' => 0.12, 'rating' => 3.6],
        10 => ['popularity' => 3, 'speed' => 1.05, 'rejects' => 0.03, 'rating' => 4.7],
    ];

    private const ALWAYS_OPEN_SHOP_ID = 5;

    private const FIRST_NAMES = ['Ana', 'Ben', 'Carla', 'Dino', 'Elena', 'Felix', 'Grace', 'Hector', 'Iris', 'Joel', 'Karen', 'Leo', 'Mara', 'Nico', 'Olive', 'Paolo', 'Rica', 'Sam', 'Tess', 'Victor'];

    private const LAST_NAMES = ['Abad', 'Bautista', 'Castillo', 'Domingo', 'Estrada', 'Flores', 'Garcia', 'Hernandez', 'Ignacio', 'Lopez', 'Mendoza', 'Navarro', 'Ocampo', 'Perez', 'Quinto', 'Ramos', 'Santos', 'Torres', 'Uy', 'Villanueva', 'Yap'];

    private const STREETS = ['Real St.', 'Avenida Veteranos', 'Burgos St.', 'Zamora St.', 'Rizal Ave.', 'Salazar St.', 'Gomez St.', 'P. Paterno St.', 'Independencia St.', 'Magsaysay Blvd.'];

    private Randomizer $random;

    private CarbonImmutable $now;

    private CarbonImmutable $start;

    public function run(): void
    {
        $this->random = new Randomizer(new Mt19937(self::RANDOM_SEED));
        $this->now = CarbonImmutable::now()->startOfSecond();
        $this->start = $this->now->subYear()->startOfDay();

        DB::transaction(function (): void {
            $this->backdateExistingAccounts();
            $this->createOrders($this->createCustomers());
        });
    }

    /** The shops and demo accounts must exist before their first order. */
    private function backdateExistingAccounts(): void
    {
        $opened = $this->start->subMonth();

        DB::table('users')->update(['created_at' => $opened]);
        DB::table('users')->whereNotNull('owner_registration_reviewed_at')->update(['owner_registration_reviewed_at' => $opened]);
        DB::table('shops')->update(['created_at' => $opened]);
    }

    /**
     * @return list<array{id: int, joined: CarbonImmutable, weight: float, shop: int}>
     */
    private function createCustomers(): array
    {
        $popularity = array_map(fn (array $shop) => $shop['popularity'], self::SHOPS);
        $password = Hash::make(Str::random(40)); // Nobody can sign in to these accounts.
        $days = (int) $this->start->diffInDays($this->now);
        $firstId = DB::table('users')->max('id') + 1;

        $customers = [['id' => self::DEMO_CUSTOMER_ID, 'joined' => $this->start, 'weight' => 6.0, 'shop' => 1]];
        $rows = [];

        for ($i = 0; $i < self::NEW_CUSTOMERS; $i++) {
            $joined = $this->chance(0.45) ? $this->start : $this->start->addDays($this->random->getInt(0, $days - 1));

            $customers[] = [
                'id' => $firstId + $i,
                'joined' => $joined,
                // Cubing makes a few customers order often and most order rarely.
                'weight' => 0.15 + 8 * $this->fraction() ** 3,
                'shop' => $this->pick($popularity),
            ];

            $rows[] = [
                'id' => $firstId + $i,
                'name' => $this->oneOf(self::FIRST_NAMES).' '.$this->oneOf(self::LAST_NAMES),
                'email' => sprintf('customer%04d@example.com', $i + 1),
                'password' => $password,
                'created_at' => $joined,
            ];
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('users')->insert($chunk);
        }

        return $customers;
    }

    private function createOrders(array $customers): void
    {
        $owners = DB::table('shops')->pluck('owner_user_id', 'id');
        $offers = DB::table('shop_services')->get()->groupBy('shop_id')->map->keyBy('service_id');
        $popularity = array_map(fn (array $shop) => $shop['popularity'], self::SHOPS);

        $orderId = DB::table('orders')->max('id') + 1;
        $orders = [];
        $history = [];

        foreach ($this->expectedOrdersPerDay() as $date => $expected) {
            $day = CarbonImmutable::parse($date);
            $active = array_filter($customers, fn (array $customer) => $customer['joined'] <= $day);
            $weights = array_column($active, 'weight', 'id');
            $homeShops = array_column($active, 'shop', 'id');

            $times = [];
            for ($i = $this->poisson($expected); $i > 0; $i--) {
                $times[] = $day->setTime($this->pick(self::HOUR_DEMAND), $this->random->getInt(0, 59), $this->random->getInt(0, 59));
            }
            sort($times);

            foreach ($times as $placedAt) {
                if ($placedAt > $this->now) {
                    break;
                }

                $customerId = $this->pick($weights);
                $shopId = $this->chance(0.78) ? $homeShops[$customerId] : $this->pick($popularity);
                $serviceId = $this->pick(array_intersect_key(
                    array_map(fn (array $service) => $service['share'], self::SERVICES),
                    $offers[$shopId]->all()
                ));

                [$order, $events] = $this->buildOrder($placedAt, $shopId, $serviceId, (float) $offers[$shopId][$serviceId]->price);

                $orders[] = [
                    'id' => $orderId,
                    'customer_id' => $customerId,
                    'shop_id' => $shopId,
                    'shop_service_id' => $offers[$shopId][$serviceId]->id,
                    ...$order,
                ];

                $previous = null;
                foreach ($events as $status => $changedAt) {
                    $history[] = [
                        'order_id' => $orderId,
                        'from_status' => $previous,
                        'to_status' => $status,
                        'changed_by_user_id' => $previous === null ? $customerId : $owners[$shopId],
                        'changed_at' => $changedAt,
                    ];
                    $previous = $status;
                }

                $orderId++;
            }
        }

        foreach (array_chunk($orders, 250) as $chunk) {
            DB::table('orders')->insert($chunk);
        }

        foreach (array_chunk($history, 500) as $chunk) {
            DB::table('order_status_history')->insert($chunk);
        }
    }

    /**
     * Spreads the target across the year using growth, weekday and month effects.
     *
     * @return array<string, float>
     */
    private function expectedOrdersPerDay(): array
    {
        $days = (int) $this->start->diffInDays($this->now);
        $demand = [];

        for ($i = 0; $i <= $days; $i++) {
            $day = $this->start->addDays($i);
            $growth = 0.75 + 0.5 * $i / $days;

            $demand[$day->toDateString()] = $growth * self::WEEKDAY_DEMAND[$day->dayOfWeek] * self::MONTH_DEMAND[$day->month];
        }

        $scale = self::TARGET_ORDERS / array_sum($demand);

        return array_map(fn (float $value) => $value * $scale, $demand);
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, CarbonImmutable>} The order and when it entered each status.
     */
    private function buildOrder(CarbonImmutable $placedAt, int $shopId, int $serviceId, float $price): array
    {
        $shop = self::SHOPS[$shopId];
        $mode = $this->pick(['walk_in' => 35, 'both' => 35, 'pickup_only' => 15, 'delivery_only' => 15]);
        $pickup = in_array($mode, ['pickup_only', 'both'], true);
        $delivery = in_array($mode, ['delivery_only', 'both'], true);
        $address = $this->random->getInt(1, 250).' '.$this->oneOf(self::STREETS).', Tacloban City';

        $pickupAt = $pickup ? $this->openHours($this->addHours($placedAt, $this->between(3, 26)), $shopId)->startOfHour()->addHour() : null;
        $workHours = self::SERVICES[$serviceId]['hours'] * $shop['speed'] * ($placedAt->isWeekend() ? 1.25 : 1.0);

        // Follow the order through each status.
        $events = ['pending' => $placedAt];
        $decidedAt = $this->openHours($this->addHours($placedAt, $this->between(0.1, 2.5)), $shopId);
        $completedAt = null;
        $promisedAt = null;

        if ($this->chance($shop['rejects'])) {
            $events['rejected'] = $decidedAt;
            $promisedAt = $this->addHours($pickupAt ?? $decidedAt, $workHours * 1.2 + 4);
        } else {
            $events['accepted'] = $decidedAt;

            if ($pickup) {
                $receivedAt = $decidedAt->max($pickupAt);
            } else {
                $events['awaiting_dropoff'] = $this->addHours($decidedAt, $this->between(0.05, 0.4));
                $receivedAt = $this->addHours($events['awaiting_dropoff'], $this->between(0.5, 20));
            }

            $events['in_progress'] = $this->openHours($this->addHours($receivedAt, $this->between(0.3, 2)), $shopId);
            $promisedAt = $this->addHours($events['in_progress'], $workHours * 1.2 + 4);

            $completedAt = $this->openHours($this->addHours($events['in_progress'], $workHours * $this->between(0.7, 1.45) + ($delivery ? $this->between(1, 4) : 0)), $shopId);
            $events['completed'] = $completedAt;
        }

        // Anything still in the future has not happened yet, which leaves recent orders open.
        $events = array_filter($events, fn (CarbonImmutable $at) => $at <= $this->now);
        $status = array_key_last($events);

        $loads = isset($events['in_progress']) ? $this->pick([1 => 50, 2 => 28, 3 => 14, 4 => 6, 5 => 2]) : null;

        $isPaid = match ($status) {
            'completed' => $this->chance($completedAt->diffInDays($this->now) > 14 ? 0.97 : 0.85),
            'in_progress' => $this->chance(0.25),
            default => false,
        };

        $yearProgress = $this->start->diffInDays($placedAt) / $this->start->diffInDays($this->now);

        $ratedAt = $status === 'completed' && $this->chance(0.45)
            ? $this->addHours($completedAt, $this->between(1, 60))
            : null;
        $isLate = $completedAt !== null && $completedAt > $promisedAt;

        if ($ratedAt !== null && $ratedAt > $this->now) {
            $ratedAt = null;
        }

        return [[
            'service_mode' => $mode,
            'pickup_address' => $pickup ? $address : null,
            'delivery_address' => $delivery ? $address : null,
            'number_of_loads' => $loads,
            'unit_price' => $price,
            'pickup_datetime' => $pickupAt,
            'delivery_datetime' => $delivery ? $this->openHours($promisedAt, $shopId)->startOfHour() : null,
            'total_price' => $price * ($loads ?? 1),
            'status' => $status,
            // GCash grows from about 38% to 58% of payments during the year.
            'payment_method' => $isPaid ? ($this->chance(0.38 + 0.20 * $yearProgress) ? 'gcash' : 'cash') : null,
            'payment_status' => $isPaid ? 'paid' : 'unpaid',
            'shop_rating' => $ratedAt ? $this->rating($shop['rating'] - ($isLate ? 1.2 : 0)) : null,
            'rated_at' => $ratedAt,
            'created_at' => $placedAt,
        ], $events];
    }

    private function rating(float $average): int
    {
        return (int) max(1, min(5, round($average + $this->between(-1.3, 1.3))));
    }

    /** Moves a time outside 7 AM to 8 PM to the next opening, except for the 24-hour shop. */
    private function openHours(CarbonImmutable $time, int $shopId): CarbonImmutable
    {
        if ($shopId === self::ALWAYS_OPEN_SHOP_ID || ($time->hour >= 7 && $time->hour < 20)) {
            return $time;
        }

        return ($time->hour >= 20 ? $time->addDay() : $time)->setTime(7, $this->random->getInt(0, 59));
    }

    private function addHours(CarbonImmutable $time, float $hours): CarbonImmutable
    {
        return $time->addSeconds((int) round($hours * 3600));
    }

    private function fraction(): float
    {
        return $this->random->getInt(0, 999_999) / 1_000_000;
    }

    private function between(float $min, float $max): float
    {
        return $min + ($max - $min) * $this->fraction();
    }

    private function chance(float $probability): bool
    {
        return $this->fraction() < $probability;
    }

    private function oneOf(array $values): string
    {
        return $values[$this->random->getInt(0, count($values) - 1)];
    }

    /** Picks a key at random, in proportion to its weight. */
    private function pick(array $weights): int|string
    {
        $target = $this->fraction() * array_sum($weights);

        foreach ($weights as $key => $weight) {
            $target -= $weight;

            if ($target < 0) {
                return $key;
            }
        }

        return array_key_last($weights);
    }

    private function poisson(float $mean): int
    {
        $limit = exp(-$mean);
        $count = 0;

        for ($product = $this->fraction(); $product > $limit; $product *= $this->fraction()) {
            $count++;
        }

        return $count;
    }
}
