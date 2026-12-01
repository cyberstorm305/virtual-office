<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;

/**
 * @extends Factory<User>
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
            'workspace_id' => fn () => app(CurrentWorkspace::class)->id(),
            'company_id' => fn (array $attributes) => app(CurrentWorkspace::class)->acrossAll(
                fn () => Company::where('workspace_id', $attributes['workspace_id'])->orderBy('id')->value('id')
                    ?? Company::forceCreate(['workspace_id' => $attributes['workspace_id'], 'name' => 'Team', 'slug' => 'team', 'accent' => '#75e6e2'])->id,
            ),
        ];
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

    /**
     * Indicate that the user has confirmed two-factor authentication.
     */
    public function withTwoFactor(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(
                collect(range(1, 8))->map(fn () => RecoveryCode::generate())->all()
            )),
            'two_factor_confirmed_at' => now(),
        ]);
    }
}
