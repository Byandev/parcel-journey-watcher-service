<?php

namespace Database\Factories;

use App\Enums\PushBatchStatus;
use App\Models\PushBatch;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PushBatch>
 */
class PushBatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $pancakeOrderId = (string) fake()->numberBetween(1, 9_999_999);

        return [
            'uuid' => (string) Str::uuid(),
            'store_id' => fake()->uuid(),
            'payload' => [[
                'pancake_order_id' => $pancakeOrderId,
                'status' => 2,
                'tracking_number' => 'JT'.fake()->numerify('##########'),
                'courier' => 'J&T Express',
                'status_reached_at' => ['9' => now()->subDay()->toIso8601String(), '2' => now()->toIso8601String()],
                'partner' => ['extend_code' => 'JT0000000001', 'partner_name' => 'J&T Express'],
                'observed_at' => now()->toIso8601String(),
                'fingerprint' => sha1($pancakeOrderId),
            ]],
            'order_count' => 1,
            'status' => PushBatchStatus::Pending,
            'attempts' => 0,
            'sealed_at' => now(),
            'next_attempt_at' => null,
        ];
    }

    public function unsealed(): static
    {
        return $this->state(fn (): array => ['sealed_at' => null]);
    }

    public function synced(?\DateTimeInterface $at = null): static
    {
        return $this->state(fn (): array => [
            'status' => PushBatchStatus::Synced,
            'synced_at' => $at ?? now(),
        ]);
    }
}
