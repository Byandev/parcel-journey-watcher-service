<?php

namespace Database\Factories;

use App\Enums\PancakeOrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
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
            'pancake_order_id' => (string) fake()->unique()->numberBetween(1, 9_999_999),
            'status' => PancakeOrderStatus::Shipped->value,
            'fingerprint' => sha1(fake()->uuid()),
            'push_batch_id' => null,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
            'changed_at' => now(),
            'finished_at' => null,
        ];
    }

    public function finished(?\DateTimeInterface $at = null): static
    {
        return $this->state(fn (): array => [
            'status' => PancakeOrderStatus::Received->value,
            'finished_at' => $at ?? now(),
        ]);
    }
}
