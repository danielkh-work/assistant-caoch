<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'status' => 'approved',
        ];
    }

    /**
     * A platform administrator, for tests that exercise the Blade admin
     * panel.
     *
     * Needed because `users.role` defaults to 'head_coach' - the enum has
     * no administrator value - so a plain factory user is indistinguishable
     * from a coach and is refused by EnsureAdminPanelAccess. Tests that act
     * on admin screens were previously authenticating as a head coach,
     * which is the very thing that made the panel reachable from a customer
     * password-reset link.
     */
    public function admin(): static
    {
        return $this->afterCreating(function ($user) {
            $user->assignRole('super_admin');
        });
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
