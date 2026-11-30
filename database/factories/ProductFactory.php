<?php

namespace Modules\Billing\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Billing\Enums\PlanKind;
use Modules\Billing\Models\Product;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $words = fake()->unique()->words(2, true);
        $name = $words.' Plan';

        return [
            'sku' => strtoupper(Str::slug($words)),
            'slug' => Str::slug($name),
            'name' => $name,
            'description' => fake()->sentence(12),
            'display_order' => fake()->numberBetween(0, 10),
            'is_visible' => true,
            'is_highlighted' => false,
            'is_active' => true,
            'features' => $this->generateFeatures(),
            'metadata' => null,
        ];
    }

    /**
     * Generate random features array.
     */
    protected function generateFeatures(): array
    {
        // The admin's shape: one bullet per line of the pricing card.
        return [
            fake()->randomElement([5, 10, 50, 100, 500, 1000]).' GB storage',
            'Up to '.fake()->randomElement([1, 5, 10, 25, 50, 100]).' users',
            fake()->randomElement(['Community', 'Email', 'Priority', '24/7']).' support',
            fake()->randomElement(['1k', '10k', '100k', 'Unlimited']).' API calls / month',
        ];
    }

    /** A plan that lets a customer try it first. */
    public function withTrial(int $days = 14): static
    {
        return $this->state(fn (array $attributes) => ['trial_days' => $days]);
    }

    public function free(): static
    {
        return $this->state(['kind' => PlanKind::Free]);
    }

    public function oneOff(): static
    {
        return $this->state(['kind' => PlanKind::OneOff]);
    }

    /** A lifetime plan, replacing the given subscription plan or a new one. */
    public function lifetime(?Product $replaces = null): static
    {
        return $this->state(fn () => [
            'kind' => PlanKind::Lifetime,
            'replaces_product_id' => $replaces->id ?? Product::factory()->create()->id,
        ]);
    }

    /**
     * Indicate that the product is active.
     */
    public function active(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => true,
        ]);
    }

    /**
     * Indicate that the product is inactive.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }

    /**
     * Indicate that the product is visible.
     */
    public function visible(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_visible' => true,
        ]);
    }

    /**
     * Indicate that the product is hidden.
     */
    public function hidden(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_visible' => false,
        ]);
    }

    /**
     * Indicate that the product is highlighted.
     */
    public function highlighted(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_highlighted' => true,
        ]);
    }

    /**
     * Set custom features for the product.
     */
    public function withFeatures(array $features): static
    {
        return $this->state(fn (array $attributes) => [
            'features' => $features,
        ]);
    }

    /**
     * Set custom metadata for the product.
     */
    public function withMetadata(array $metadata): static
    {
        return $this->state(fn (array $attributes) => [
            'metadata' => $metadata,
        ]);
    }

    /**
     * Create a complete starter plan.
     */
    public function starter(): static
    {
        return $this->state(fn (array $attributes) => [
            'name' => 'Starter Plan',
            'sku' => 'STARTER',
            'slug' => 'starter-plan',
            'display_order' => 1,
            'is_active' => true,
            'is_visible' => true,
            'features' => [
                'storage_gb' => 10,
                'max_users' => 3,
                'support' => 'email',
                'api_calls_per_month' => 10000,
            ],
        ]);
    }

    /**
     * Create a complete pro plan.
     */
    public function pro(): static
    {
        return $this->state(fn (array $attributes) => [
            'name' => 'Pro Plan',
            'sku' => 'PRO',
            'slug' => 'pro-plan',
            'display_order' => 2,
            'is_active' => true,
            'is_visible' => true,
            'is_highlighted' => true,
            'features' => [
                'storage_gb' => 100,
                'max_users' => 10,
                'support' => 'priority',
                'api_calls_per_month' => 100000,
            ],
        ]);
    }

    /**
     * Create a complete enterprise plan.
     */
    public function enterprise(): static
    {
        return $this->state(fn (array $attributes) => [
            'name' => 'Enterprise Plan',
            'sku' => 'ENTERPRISE',
            'slug' => 'enterprise-plan',
            'display_order' => 3,
            'is_active' => true,
            'is_visible' => true,
            'features' => [
                'storage_gb' => 1000,
                'max_users' => 100,
                'support' => '24/7',
                'api_calls_per_month' => 'unlimited',
            ],
        ]);
    }
}
