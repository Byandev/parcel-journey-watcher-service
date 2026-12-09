<?php

namespace Database\Factories;

use App\Enums\PancakeOrderStatus;
use App\Enums\SweepKind;
use App\Enums\SweepStatus;
use App\Models\Sweep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Sweep>
 */
class SweepFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => fake()->uuid(),
            'kind' => SweepKind::Shipped,
            'statuses' => PancakeOrderStatus::codes(PancakeOrderStatus::open()),
            'window_from' => now()->startOfMonth(),
            'window_to' => now(),
            'last_page' => 0,
            'orders_seen' => 0,
            'orders_changed' => 0,
            'status' => SweepStatus::Done,
            'started_at' => now(),
            'finished_at' => now(),
        ];
    }
}
