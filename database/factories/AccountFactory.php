<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Account;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Account> */
final class AccountFactory extends Factory
{
    protected $model = Account::class;

    public function definition(): array
    {
        return [
            'external_id' => 'acct_'.Str::lower(Str::random(32)),
            'display_name' => fake()->firstName(),
            'is_authenticated' => true,
            'in_scope' => true,
        ];
    }

    public function backfilled(): static
    {
        return $this->state(fn () => ['backfilled_at' => now()->subDay()]);
    }
}
