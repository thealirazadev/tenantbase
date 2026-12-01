<?php

namespace Database\Factories;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use TenantBase\Tenancy\Tenancy;
use TenantBase\Tenancy\UsageMeter;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::limit(Str::slug($name), 24, '').'-'.Str::lower(Str::random(6)),
            'plan' => config('plans.default'),
            'suspended_at' => null,
        ];
    }

    /**
     * Every real tenant has its gauge counters from provisioning on, so a
     * factory tenant gets them too, starting empty.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (Tenant $tenant): void {
            app(Tenancy::class)->runAs($tenant, fn () => app(UsageMeter::class)->seed([
                'projects' => 0,
                'members' => 0,
            ]));
        });
    }

    public function suspended(): static
    {
        return $this->state(fn (array $attributes): array => ['suspended_at' => now()]);
    }
}
