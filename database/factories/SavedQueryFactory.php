<?php

namespace Database\Factories;

use App\Models\DatabaseConnection;
use App\Models\SavedQuery;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedQuery>
 */
class SavedQueryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'database_connection_id' => DatabaseConnection::factory(),
            'user_id' => fn (array $attributes) => DatabaseConnection::query()->whereKey($attributes['database_connection_id'])->value('user_id'),
            'name' => fake()->words(2, true),
            'note' => null,
            'sql_body' => 'select 1',
        ];
    }
}
