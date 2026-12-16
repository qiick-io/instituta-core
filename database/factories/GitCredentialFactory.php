<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\GitCredentialKindEnum;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<GitCredential>
 */
class GitCredentialFactory extends Factory
{
    protected $model = GitCredential::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $secret = 'ghs_'.fake()->sha256();

        return [
            'id' => Str::uuid7()->toString(),
            'organisation_id' => Organisation::factory(),
            'name' => fake()->words(2, true),
            'host' => 'github.com',
            'kind' => GitCredentialKindEnum::GithubFineGrained,
            'username' => null,
            'secret' => $secret,
            'secret_hint' => substr($secret, -4),
            'expires_at' => now()->addDays(30),
            'last_used_at' => null,
            'created_by' => User::factory(),
        ];
    }

    public function expired(): static
    {
        return $this->state(fn (): array => [
            'expires_at' => now()->subDay(),
        ]);
    }

    public function forHost(string $host): static
    {
        return $this->state(fn (): array => [
            'host' => strtolower($host),
        ]);
    }
}
