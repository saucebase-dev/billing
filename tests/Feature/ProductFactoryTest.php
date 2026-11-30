<?php

namespace Modules\Billing\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Billing\Models\Product;
use Tests\TestCase;

class ProductFactoryTest extends TestCase
{
    use RefreshDatabase;

    /** Two random words collided on the unique slug in CI (billing#44), and one unique word runs out after about 180 SKUs. */
    public function test_many_products_get_their_own_slug_and_sku(): void
    {
        Product::factory()->count(500)->create();

        $this->assertSame(500, Product::query()->distinct()->count('slug'));
        $this->assertSame(500, Product::query()->distinct()->count('sku'));
    }

    /** The admin edits `features` as a list of bullets: Filament 5.12.2 refuses a factory row of numbers keyed by name. */
    public function test_features_are_the_bullets_the_admin_form_edits(): void
    {
        $features = Product::factory()->make()->features;

        $this->assertIsList($features);
        $this->assertNotEmpty($features);
        $this->assertContainsOnlyString($features);
    }
}
